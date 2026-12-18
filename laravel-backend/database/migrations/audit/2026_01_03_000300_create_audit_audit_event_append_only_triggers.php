<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Append-only audit log (M35, P03-T09). In PostgreSQL the application role simply has no
 * UPDATE/DELETE grant on audit.audit_event; the grants script keeps that (database/grants).
 * These triggers make the same promise hold for every account, the migration owner included,
 * so a changed or erased audit row is impossible from the application as well as from a
 * console. Dropping the table (migrate:fresh) is not affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger audit_audit_event_no_update before update on audit_audit_event for each row
                signal sqlstate '45000' set message_text = 'audit_audit_event is append-only'
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger audit_audit_event_no_delete before delete on audit_audit_event for each row
                signal sqlstate '45000' set message_text = 'audit_audit_event is append-only'
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('drop trigger if exists audit_audit_event_no_update');
        DB::unprepared('drop trigger if exists audit_audit_event_no_delete');
    }
};
