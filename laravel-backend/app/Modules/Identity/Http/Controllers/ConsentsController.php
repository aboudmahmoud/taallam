<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\Consent;
use App\Modules\Identity\Models\ConsentPurpose;
use App\Modules\Identity\Users\IdentityService;
use App\Platform\Http\Input;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Consents (C14, Kotlin `UsersController` consent endpoints). */
final readonly class ConsentsController
{
    public function __construct(private IdentityService $identity, private TenantContext $context) {}

    /** @return list<array<string, mixed>> */
    public function list(Request $request): array
    {
        $query = $request->validate(['subjectUserId' => ['nullable', 'uuid']]);
        $subject = Input::string($query, 'subjectUserId');

        return array_map(self::view(...), $this->identity->consentsOf($subject === null ? $this->context->require()->requireUser() : strtolower($subject)));
    }

    public function grant(Request $request): JsonResponse
    {
        $body = $request->validate([
            'subjectUserId' => ['required', 'uuid'],
            'purpose' => ['required', Rule::in(array_column(ConsentPurpose::cases(), 'value'))],
            'policyVersion' => ['required', 'string'],
        ]);

        return response()->json(self::view($this->identity->grantConsent(
            strtolower((string) $body['subjectUserId']), ConsentPurpose::from((string) $body['purpose']), (string) $body['policyVersion'],
        )), 201);
    }

    public function revoke(string $id): Response
    {
        $this->identity->revokeConsent(strtolower($id));

        return response()->noContent();
    }

    /** @return array<string, mixed> contract `Consent` */
    private static function view(Consent $c): array
    {
        return [
            'id' => $c->id,
            'subjectUserId' => $c->subject_user_id,
            'grantedByUserId' => $c->granted_by_user_id,
            'purpose' => $c->purpose->value,
            'policyVersion' => $c->policy_version,
            'grantedAt' => Instant::toJson($c->granted_at),
            'revokedAt' => $c->revoked_at === null ? null : Instant::toJson($c->revoked_at),
        ];
    }
}
