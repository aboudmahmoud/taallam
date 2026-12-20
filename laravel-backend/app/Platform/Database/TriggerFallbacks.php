<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The work of the triggers, done by model events where the database has none ({@see Triggers}).
 * Each method does nothing while triggers are on.
 *
 * @tenant-reviewed: every statement names the tenant_id and id of the row the event is about
 */
final class TriggerFallbacks
{
    /**
     * identity_phone_directory after an insert, update or soft delete of identity_user_account (as
     * identity_user_account_phone_directory_ins/_upd): one row per live account with a phone. Deletes before it
     * inserts, so it also leaves the directory right where the trigger already ran.
     */
    public static function syncPhoneDirectory(Model $account, string $event): void
    {
        if (Triggers::enabled() || ($event === 'updated' && ! $account->wasChanged(['phone_e164', 'deleted_at']))) {
            return;
        }
        $deleted = $event === 'deleted';
        $tenant = $account->getAttribute('tenant_id');
        $user = $account->getKey();
        $phone = $account->getAttributes()['phone_e164'] ?? null;
        DB::table('identity_phone_directory')->where('tenant_id', $tenant)->where('user_id', $user)->delete();
        if (! $deleted && ($account->getAttributes()['deleted_at'] ?? null) === null && is_string($phone)) {
            DB::table('identity_phone_directory')->insert(['phone_hash' => hash('sha256', $phone), 'tenant_id' => $tenant, 'user_id' => $user]);
        }
    }

    /** grading_mark_published_guard_upd/_del: a published mark changes only inside an amendment. */
    public static function guardPublishedMark(Model $mark): void
    {
        if (Triggers::enabled() || ! (bool) $mark->getOriginal('published')) {
            return;
        }
        if (! (new SessionFlags(DB::connection()))->isOn(SessionFlags::MARK_AMENDMENT)) {
            throw new LogicException("published mark {$mark->getKey()} can only change through an amendment");
        }
    }
}
