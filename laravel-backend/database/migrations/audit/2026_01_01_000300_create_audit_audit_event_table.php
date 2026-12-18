<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * audit.audit_event (Flyway V0300) → audit_audit_event (04 Appendix A). Append-only: the
 * application database user gets no UPDATE/DELETE on it (03 §5.1 L8, deployment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_audit_event', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('actor_user_id')->nullable();
            $table->uuid('support_session_id')->nullable();
            $table->string('action', 191);
            $table->string('entity_type', 64);
            $table->uuid('entity_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 64)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('request_id', 64)->nullable();
            $table->dateTime('at', 6);
            $table->index(['tenant_id', 'entity_type', 'entity_id'], 'audit_entity_idx');
            $table->index(['tenant_id', 'actor_user_id', 'at'], 'audit_actor_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_audit_event');
    }
};
