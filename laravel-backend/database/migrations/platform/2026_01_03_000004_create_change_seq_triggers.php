<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * platform.bump_change_seq (Flyway V0001/V0900/V1000) → BEFORE INSERT / BEFORE UPDATE
 * triggers that give every written row of the offline-synced tables the next value of
 * platform_change_seq (04 §5.2). LAST_INSERT_ID(expr) inside a trigger is restored when the
 * trigger ends, so the application's LAST_INSERT_ID() is not affected.
 */
return new class extends Migration
{
    private const array TABLES = ['scheduling_timetable_entry', 'scheduling_substitution', 'attendance_session'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            foreach (['insert' => 'ins', 'update' => 'upd'] as $event => $suffix) {
                DB::unprepared(<<<SQL
                    create trigger {$table}_change_seq_{$suffix} before {$event} on {$table} for each row
                    begin
                      update platform_change_seq set value = last_insert_id(value + 1) where id = 1;
                      set new.change_seq = last_insert_id();
                    end
                    SQL);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::unprepared("drop trigger if exists {$table}_change_seq_ins");
            DB::unprepared("drop trigger if exists {$table}_change_seq_upd");
        }
    }
};
