<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sequence platform.change_seq (Flyway V0001, offline sync cursors) → a one-row counter table
 * (04 §5.2). The `bump_change_seq` triggers of the synced tables (timetable entry,
 * substitution, attendance session) run `UPDATE platform_change_seq SET value =
 * LAST_INSERT_ID(value + 1) WHERE id = 1` and use LAST_INSERT_ID(); they arrive with those
 * tables. The ETL sets `value` to the PostgreSQL sequence position.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_change_seq', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('value');
        });

        DB::table('platform_change_seq')->insert(['id' => 1, 'value' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_change_seq');
    }
};
