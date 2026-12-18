<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * platform.consumed_event (Flyway V0001) → platform_consumed_event (04 Appendix A):
 * one row per (consumer, event) delivered; the primary key is the de-duplication.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_consumed_event', function (Blueprint $table): void {
            $table->string('consumer', 255)->collation('utf8mb4_bin');
            $table->uuid('event_id');
            $table->dateTime('consumed_at', 6)->useCurrent();
            $table->primary(['consumer', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_consumed_event');
    }
};
