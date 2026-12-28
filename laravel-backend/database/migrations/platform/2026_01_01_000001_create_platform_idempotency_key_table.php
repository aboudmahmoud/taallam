<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * platform.idempotency_key (Flyway V0001) → platform_idempotency_key (04 Appendix A).
 *
 * `key` uses a binary collation: PostgreSQL `text` equality is case-sensitive, the
 * default utf8mb4_0900_ai_ci is not, and `Abc` must not replay the response of `abc`.
 * Keys are cut to 64 characters by the middleware, as in Kotlin. `status` 0 = in progress.
 * Tenant isolation: accessed through TenantDB only; rows older than 24 h are purged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_idempotency_key', function (Blueprint $table): void {
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->string('key', 64)->collation('utf8mb4_bin');
            $table->char('request_hash', 64)->charset('ascii')->collation('ascii_bin');
            $table->integer('status');
            $table->mediumText('response_body')->nullable();
            $table->string('content_type', 255)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->primary(['tenant_id', 'user_id', 'key']);
            $table->index('created_at', 'idempotency_key_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_idempotency_key');
    }
};
