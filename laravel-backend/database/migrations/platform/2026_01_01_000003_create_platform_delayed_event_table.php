<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * platform.delayed_event (Flyway V0003) → platform_delayed_event (04 Appendix A).
 *
 * The partial unique index `(tenant_id, dedup_key) WHERE status = 'PENDING'` becomes a
 * virtual column `pending_key` (the key while PENDING, else NULL) with a plain unique
 * index (04 §4.3): released and cancelled rows never conflict. No tenant scope: the relay
 * reads all tenants; every other statement filters by tenant explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_delayed_event', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('dedup_key', 255)->collation('utf8mb4_bin');
            $table->dateTime('due_at', 6);
            $table->string('event_type', 150);
            $table->string('aggregate_type', 100);
            $table->uuid('aggregate_id');
            $table->json('payload');
            $table->string('status', 16)->default('PENDING');
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('released_at', 6)->nullable();
            $table->string('pending_key', 255)->collation('utf8mb4_bin')->nullable()
                ->virtualAs("case when status = 'PENDING' then dedup_key end");
            $table->unique(['tenant_id', 'pending_key'], 'delayed_event_pending_key');
            $table->index(['status', 'due_at'], 'delayed_event_due');
        });

        DB::statement("alter table platform_delayed_event add constraint delayed_event_status_chk check (status in ('PENDING', 'RELEASED', 'CANCELLED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_delayed_event');
    }
};
