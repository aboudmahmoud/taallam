<?php

declare(strict_types=1);

namespace App\Modules\Content\Library;

use App\Modules\Content\Events\ContentViewed;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/**
 * Records that a student opened a published item, once per item (Kotlin `ContentViews`, R27.1). How often or how long
 * they read it is not kept: engagement needs only whether they did (data minimisation for minors, Law 151/2020).
 */
final readonly class ContentViews
{
    public function __construct(private OutboxWriter $outbox, private TenantContext $context) {}

    /** Call after the item was served to the caller, so it is known to be visible to them. */
    public function record(string $contentId): void
    {
        $ctx = $this->context->require();
        if ($ctx->scope->kind !== AccessScope::SELF || $ctx->scope->personId === null) {
            return;
        }
        $student = $ctx->scope->personId;
        $tenant = $ctx->requireTenant();
        $now = CarbonImmutable::now('UTC');
        TenantDB::transaction(function () use ($tenant, $contentId, $student, $now): void {
            $first = TenantDB::insertOrIgnore('content_content_view', ['content_id' => $contentId, 'student_id' => $student, 'first_viewed_at' => $now->format('Y-m-d H:i:s.u')]);
            if ($first > 0) {
                $this->outbox->record(new ContentViewed($tenant, $contentId, $student, $now));
            }
        });
    }
}
