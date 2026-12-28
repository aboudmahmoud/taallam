<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Effects of the test outbox consumers: one row per handled delivery (no uniqueness on purpose). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_delivery', function (Blueprint $table): void {
            $table->id();
            $table->string('consumer', 100);
            $table->uuid('event_id');
            $table->uuid('event_tenant_id');
            $table->uuid('context_tenant_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('test_delivery');
    }
};
