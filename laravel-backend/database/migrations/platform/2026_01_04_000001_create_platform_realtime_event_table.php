<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Not in Flyway: MySQL has no LISTEN/NOTIFY, so the `database` realtime bus (P09) hands chat events to the gateways
 * through this short-lived table. Rows carry ids only and are purged after a few minutes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_realtime_event', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('channel', 64);
            $table->text('payload');
            $table->dateTime('created_at', 6);
            $table->index('created_at', 'realtime_event_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_realtime_event');
    }
};
