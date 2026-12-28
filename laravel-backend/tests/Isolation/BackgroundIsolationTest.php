<?php

declare(strict_types=1);

namespace Tests\Isolation;

use App\Modules\Communication\Realtime\ChatRealtime;
use App\Platform\Cache\ResultCache;
use App\Platform\Cache\TenantLocks;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

/*
| Leaks outside the request path (P13-T02): the result cache, named locks, stored files, realtime delivery, the scheduler
| and requests that follow one another in the same worker (as under Octane).
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->a = ChatSchool::setup('bg-a', 1401, $this->otp);
    $this->b = ChatSchool::setup('bg-b', 1402, $this->otp);
});

it('keeps cached results and locks inside their tenant', function (): void {
    $in = fn (array $school, \Closure $work): mixed => resolve(TenantContext::class)->runWith(new RequestContext(tenantId: $school['tenantId']), $work);
    $cache = resolve(ResultCache::class);
    expect($in($this->a, fn () => $cache->get('iso', ['x' => 1], static fn (): string => 'A')))->toBe('A')
        ->and($in($this->b, fn () => $cache->get('iso', ['x' => 1], static fn (): string => 'B')))->toBe('B')
        ->and($in($this->a, fn () => $cache->get('iso', ['x' => 1], static fn (): string => 'again')))->toBe('A');

    $locks = resolve(TenantLocks::class);
    $held = $in($this->a, fn () => $locks->lock('sweep', 30));
    expect($held->get())->toBeTrue()
        ->and($in($this->b, fn () => $locks->lock('sweep', 30)->get()))->toBeTrue()
        ->and($in($this->a, fn () => $locks->lock('sweep', 30)->get()))->toBeFalse();
    $held->release();
});

it('serves a stored file only inside its tenant, stored under its tenant', function (): void {
    $bytes = "id,name\n1,x\n";
    $ticket = $this->postJson('/api/v1/files', ['fileName' => 'b.csv', 'mime' => 'text/csv', 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $this->b['owner'])->assertCreated();
    $this->call('PUT', $ticket->json('uploadUrl'), [], [], [], $this->transformHeadersToServerVars($this->b['owner'] + ['Content-Type' => 'text/csv']), $bytes)->assertOk();
    $id = $ticket->json('fileId');

    $this->getJson("/api/v1/files/{$id}", $this->a['owner'])->assertNotFound();
    $this->call('PUT', $ticket->json('uploadUrl'), [], [], [], $this->transformHeadersToServerVars($this->a['owner'] + ['Content-Type' => 'text/csv']), 'x')->assertNotFound();
    // The signed link works for B and names B; pointed at A it opens nothing.
    $url = (string) $this->getJson("/api/v1/files/{$id}", $this->b['owner'])->assertOk()->json('downloadUrl');
    expect($this->get($url)->assertOk()->streamedContent())->toBe($bytes);
    $this->get(str_replace('t='.$this->b['tenantId'], 't='.$this->a['tenantId'], $url))->assertNotFound();
    $this->get("/api/v1/files/{$id}/content", $this->a['owner'])->assertNotFound();
    expect(GradingClass::asSystem($this->b['tenantId'], static fn () => DB::table('files_file_object')->where('id', $id)->value('storage_key')))
        ->toContain($this->b['tenantId']);
});

it('delivers a realtime event only inside the tenant it names', function (): void {
    $conversation = (string) $this->postJson('/api/v1/conversations', ['kind' => 'CLASS', 'contextRef' => $this->b['s']->classes['G1-A']], $this->b['teacher'])
        ->assertCreated()->json('id');
    $realtime = resolve(ChatRealtime::class);
    $everyone = static fn (string $user): bool => true;

    expect($realtime->deliver('chat', ['t' => $this->a['tenantId'], 'c' => $conversation, 'type' => 'conversation'], $everyone))->toBe([])
        ->and($realtime->deliver('chat', ['t' => $this->b['tenantId'], 'c' => $conversation, 'type' => 'conversation'], $everyone))->not->toBe([])
        ->and(resolve(TenantContext::class)->hasTenant())->toBeFalse();
});

it('runs every scheduled command over two tenants and leaves no context behind', function (): void {
    $commands = [];
    foreach (resolve(Schedule::class)->events() as $event) {
        if (preg_match("/artisan['\"]?\\s+['\"]?([a-z0-9:-]+)/", (string) $event->command, $m) === 1) {
            $commands[] = $m[1];
        }
    }
    expect(count($commands))->toBeGreaterThan(10);
    foreach (array_unique($commands) as $command) {
        expect(Artisan::call($command))->toBe(0, "{$command}: ".Artisan::output())
            ->and(resolve(TenantContext::class)->hasTenant())->toBeFalse("{$command} left a tenant in the context");
    }
});

it('answers each request in its own tenant when requests follow one another in one worker', function (): void {
    foreach ([$this->a, $this->b, $this->a, $this->b] as $school) {
        expect($this->getJson('/api/v1/auth/me', $school['owner'])->assertOk()->json('tenant.tenantCode'))->toBe($school['code']);
        $this->getJson('/api/v1/classes', [])->assertUnauthorized();
        expect(resolve(TenantContext::class)->hasTenant())->toBeFalse();
    }
});
