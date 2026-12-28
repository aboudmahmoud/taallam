<?php

declare(strict_types=1);

use App\Platform\Database\Triggers;
use Illuminate\Database\Migrations\Migration;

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
        Triggers::create(<<<'SQL'
            create trigger audit_audit_event_no_update before update on audit_audit_event for each row
                signal sqlstate '45000' set message_text = 'audit_audit_event is append-only'
            SQL);
        Triggers::create(<<<'SQL'
            create trigger audit_audit_event_no_delete before delete on audit_audit_event for each row
                signal sqlstate '45000' set message_text = 'audit_audit_event is append-only'
            SQL);
    }

    public function down(): void
    {
        Triggers::drop('audit_audit_event_no_update');
        Triggers::drop('audit_audit_event_no_delete');
    }
};
