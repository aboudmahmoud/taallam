<?php

declare(strict_types=1);

use App\Platform\Database\SessionFlags;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * grading.protect_published_mark (Flyway V1500) → BEFORE UPDATE / BEFORE DELETE triggers on
 * grading_mark (04 §5.1). A published mark changes only while the connection carries
 * `@taallam_mark_amendment = 'on'`, which the amendment action sets and always resets
 * ({@see SessionFlags}); otherwise SQLSTATE 45000.
 * PostgreSQL scoped the flag to the transaction; a MySQL user variable lives for the
 * connection, so the reset in `finally` is what keeps it from leaking.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['update' => 'upd', 'delete' => 'del'] as $event => $suffix) {
            DB::unprepared(<<<SQL
                create trigger grading_mark_published_guard_{$suffix} before {$event} on grading_mark for each row
                begin
                  declare message varchar(128);
                  if old.published and coalesce(@taallam_mark_amendment, '') <> 'on' then
                    set message = concat('published mark ', old.id, ' can only change through an amendment');
                    signal sqlstate '45000' set message_text = message;
                  end if;
                end
                SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists grading_mark_published_guard_upd');
        DB::unprepared('drop trigger if exists grading_mark_published_guard_del');
    }
};
