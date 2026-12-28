<?php

declare(strict_types=1);

namespace App\Platform\Database;

use App\Platform\Audit\DatabaseAuditTrail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The database triggers (P02-T06, 04 §5.1–§5.3) and their stand-in for hosts where they cannot be created.
 *
 * With binary logging on, MySQL and MariaDB let only a SUPER user create triggers unless
 * log_bin_trust_function_creators is ON (error 1419). Shared hosting gives neither. Config `taallam.database.triggers`:
 *
 *  - auto (default): the migrations try to create the triggers and skip them on error 1419; whether the database
 *    has them is then the record of the mode, read once per process;
 *  - true: the triggers are required (a 1419 fails the migration);
 *  - false: the migrations do not create them.
 *
 * Without triggers the application does their work:
 *
 *  - change_seq of the offline-synced tables: {@see Concerns\BumpsChangeSeq} and {@see ChangeSeq::touch()};
 *  - identity_phone_directory: {@see TriggerFallbacks::syncPhoneDirectory()};
 *  - the published-mark guard: model events ({@see TriggerFallbacks::guardPublishedMark()}). They see writes through
 *    the model only; the trigger also caught query-builder writes;
 *  - the append-only audit log has no stand-in: the application only inserts into audit_audit_event
 *    ({@see DatabaseAuditTrail}), the trigger was a defence in depth.
 *
 * The stand-ins are written so that they do no harm where the triggers exist as well.
 */
final class Triggers
{
    /** One trigger of migration 2026_01_03_002200; it exists exactly when the triggers were created. */
    private const string PROBE = 'identity_user_account_phone_directory_ins';

    private static ?bool $present = null;

    public static function enabled(): bool
    {
        return match (self::setting()) {
            'true' => true,
            'false' => false,
            default => self::$present ??= DB::selectOne(
                'select count(*) as n from information_schema.triggers where trigger_schema = database() and trigger_name = ?', [self::PROBE],
            )->n > 0,
        };
    }

    /** Reads the database again on the next {@see enabled()}: after migrations, and in tests. */
    public static function forget(): void
    {
        self::$present = null;
    }

    /**
     * Creates one trigger in a migration; skips it when triggers are off, or in auto mode when the user may not create them.
     *
     * @param  literal-string  $sql
     */
    public static function create(string $sql): void
    {
        self::forget();
        if (self::setting() === 'false') {
            return;
        }
        try {
            DB::unprepared($sql);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1419) {
                throw $e;
            }
            if (self::setting() === 'true') {
                throw new RuntimeException('The database user may not create triggers (binary logging is on and the user has no SUPER '
                    .'privilege). Set TAALLAM_DB_TRIGGERS=auto in .env, then run the migrations again.', 0, $e);
            }
            Log::warning('Database triggers skipped: the user may not create them (error 1419); the application does their work');
        }
    }

    /**
     * Drops one trigger in a migration's down(); harmless when it was never created.
     *
     * @param  literal-string  $name
     */
    public static function drop(string $name): void
    {
        self::forget();
        DB::unprepared("drop trigger if exists {$name}");
    }

    private static function setting(): string
    {
        $value = config('taallam.database.triggers', 'auto');

        return match ($value) {
            true, 'true', '1' => 'true',
            false, 'false', '0' => 'false',
            default => 'auto',
        };
    }
}
