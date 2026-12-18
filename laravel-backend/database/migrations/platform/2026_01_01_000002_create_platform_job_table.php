<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * platform.job (Flyway V0002) → platform_job (04 Appendix A): the API-visible record of long
 * work (`GET /api/v1/jobs/{id}`). Tenant-owned: accessed through TenantDB only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_job', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('kind', 64);
            $table->string('status', 16);
            $table->integer('progress')->default(0);
            $table->uuid('result_file_id')->nullable();
            $table->json('result')->nullable();
            $table->json('error')->nullable();
            $table->uuid('created_by')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['tenant_id', 'created_at'], 'job_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_job');
    }
};
