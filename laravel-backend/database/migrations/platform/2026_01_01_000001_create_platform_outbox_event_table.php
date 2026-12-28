<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * platform.outbox_event (Flyway V0001) → platform_outbox_event (04 Appendix A).
 * No tenant scope: only the writer (in the tenant's transaction) and the relay touch it.
 * The partial index `outbox_unpublished (occurred_at) WHERE published_at IS NULL` becomes
 * `(published_at, occurred_at)` (04 §4.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_outbox_event', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('aggregate_type', 100);
            $table->uuid('aggregate_id');
            $table->string('event_type', 150);
            $table->json('payload');
            $table->dateTime('occurred_at', 6);
            $table->dateTime('published_at', 6)->nullable();
            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->index(['published_at', 'occurred_at'], 'outbox_unpublished');
            $table->index(['tenant_id', 'occurred_at'], 'outbox_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_outbox_event');
    }
};
