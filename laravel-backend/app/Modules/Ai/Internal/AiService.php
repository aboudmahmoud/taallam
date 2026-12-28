<?php

declare(strict_types=1);

namespace App\Modules\Ai\Internal;

use App\Modules\Ai\Api\AiAnswer;
use App\Modules\Ai\Api\AiModel;
use App\Modules\Ai\Api\AiRefused;
use App\Modules\Ai\Api\AiRequest;
use App\Modules\Ai\Api\AiUnavailable;
use App\Platform\Audit\AuditTrail;
use App\Platform\Cache\TenantLocks;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The institution's agreement to AI processing, the daily limit and the request log (Kotlin `AiService`, C6).
 *
 * @phpstan-type Settings array{configured: bool, termsVersion: string, accepted: bool, acceptedAt: string|null, dailyLimit: int, usedToday: int}
 */
final readonly class AiService
{
    public const string TERMS_VERSION = '2026-12';

    private const int DEFAULT_LIMIT = 50;

    public function __construct(private Application $app, private AuditTrail $audit, private TenantContext $context, private TenantLocks $locks) {}

    /** @return Settings */
    public function settings(): array
    {
        return TenantDB::transaction(function (): array {
            $a = $this->agreement();

            return [
                'configured' => $this->model() !== null, 'termsVersion' => self::TERMS_VERSION, 'accepted' => $a !== null && $a['version'] === self::TERMS_VERSION,
                'acceptedAt' => $a === null ? null : Instant::toJson($a['at']), 'dailyLimit' => $a['limit'] ?? self::DEFAULT_LIMIT, 'usedToday' => $this->used(),
            ];
        });
    }

    /**
     * The institution's owner accepts the terms: lesson titles and objectives may be sent to the AI provider, personal data never.
     *
     * @return Settings
     */
    public function accept(string $termsVersion, ?int $dailyLimit): array
    {
        if ($termsVersion !== self::TERMS_VERSION) {
            throw new DomainProblem('terms-outdated', 'Read and accept the current terms', ['termsVersion' => self::TERMS_VERSION]);
        }
        TenantDB::transaction(function () use ($dailyLimit): void {
            $limit = $dailyLimit ?? $this->agreement()['limit'] ?? self::DEFAULT_LIMIT;
            if ($limit < 1 || $limit > 1000) {
                throw new DomainProblem('invalid-limit', 'The daily limit is 1 to 1000');
            }
            $ctx = $this->context->require();
            TenantDB::upsert('ai_agreement', [
                'terms_version' => self::TERMS_VERSION, 'accepted_by' => $ctx->requireUser(), 'accepted_at' => Instant::toDb(CarbonImmutable::now('UTC')), 'daily_limit' => $limit,
            ], ['tenant_id'], ['terms_version', 'accepted_by', 'accepted_at', 'daily_limit']);
            $this->audit->record('ai.agreement.accept', 'AiAgreement', $this->context->tenantId(), after: ['termsVersion' => self::TERMS_VERSION, 'dailyLimit' => $limit]);
        });

        return $this->settings();
    }

    public function withdraw(): void
    {
        TenantDB::transaction(function (): void {
            if (TenantDB::table('ai_agreement')->delete() > 0) {
                $this->audit->record('ai.agreement.withdraw', 'AiAgreement', $this->context->tenantId());
            }
        });
    }

    public function requireAvailable(): void
    {
        if ($this->model() === null) {
            throw new DomainProblem('ai-not-configured', 'AI is not set up on this server');
        }
        $a = $this->agreement();
        if ($a === null || $a['version'] !== self::TERMS_VERSION) {
            throw new DomainProblem('ai-agreement-required', 'The institution must accept the AI data processing terms first');
        }
        if ($this->used() >= $a['limit']) {
            throw new DomainProblem('ai-daily-limit', "Today's AI requests are used up", ['limit' => $a['limit']]);
        }
    }

    public function generate(AiRequest $request): AiAnswer
    {
        $id = (string) Str::uuid7();
        // One at a time per institution while counting, so parallel requests cannot pass the limit together.
        $lock = $this->locks->lock('ai', 30);
        $lock->block(30);
        try {
            TenantDB::transaction(function () use ($id, $request): void {
                $this->requireAvailable();
                TenantDB::insert('ai_request_log', [
                    'id' => $id, 'purpose' => $request->purpose, 'user_id' => $this->context->require()->userId, 'status' => 'RUNNING', 'at' => Instant::toDb(CarbonImmutable::now('UTC')),
                ]);
            });
        } finally {
            $lock->release();
        }
        $model = $this->model() ?? throw new DomainProblem('ai-not-configured', 'AI is not set up on this server');
        try {
            $answer = $model->generate($request->instructions, PiiScrubber::clean($request->prompt), $request->schema);
        } catch (AiRefused $e) {
            $this->finish($id, 'REFUSED', null);

            throw $e;
        } catch (AiUnavailable $e) {
            Log::warning("AI request {$id} failed: ".$e->getMessage());
            $this->finish($id, 'FAILED', null);

            throw new DomainProblem('ai-unavailable', 'The AI service did not answer. Try again later');
        }
        $this->finish($id, 'SUCCEEDED', $answer);

        return $answer;
    }

    private function finish(string $id, string $status, ?AiAnswer $answer): void
    {
        TenantDB::table('ai_request_log')->where('id', $id)->update([
            'status' => $status, 'model' => $answer?->model, 'input_tokens' => $answer->inputTokens ?? 0, 'output_tokens' => $answer->outputTokens ?? 0,
        ]);
    }

    private function model(): ?AiModel
    {
        return $this->app->bound(AiModel::class) ? $this->app->make(AiModel::class) : null;
    }

    /** @return array{version: string, at: CarbonImmutable, limit: int}|null */
    private function agreement(): ?array
    {
        $r = TenantDB::table('ai_agreement')->first(['terms_version', 'accepted_at', 'daily_limit']);
        if ($r === null) {
            return null;
        }

        return ['version' => (string) $r->terms_version, 'at' => CarbonImmutable::parse((string) $r->accepted_at, 'UTC'), 'limit' => (int) $r->daily_limit];
    }

    /** Requests in the last 24 hours. */
    private function used(): int
    {
        return TenantDB::table('ai_request_log')->where('at', '>', Instant::toDb(CarbonImmutable::now('UTC')->subDay()))->count();
    }
}
