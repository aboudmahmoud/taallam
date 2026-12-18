<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * platform.sync_op (Flyway V0003) → platform_sync_op (04 Appendix A): offline sync operation
 * log (ADR-0006), (tenant, user, op id) → outcome, kept 30 days so replays answer DUPLICATE.
 * Tenant-owned: accessed through TenantDB only. Used by the sync endpoints (P05).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_sync_op', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->uuid('op_id');
            $table->string('op_type', 100);
            $table->string('status', 32);
            $table->json('result')->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->primary(['tenant_id', 'user_id', 'op_id']);
            $table->index('created_at', 'sync_op_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_sync_op');
    }
};
