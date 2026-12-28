<?php

declare(strict_types=1);

namespace App\Platform\Database\Concerns;

use App\Platform\Database\ChangeSeq;
use App\Platform\Database\Triggers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Gives a written row the next change_seq when the database has no triggers to do it ({@see Triggers}):
 * on insert, on update and on a soft delete, which Eloquent writes without the updating event.
 *
 * @phpstan-require-extends Model
 */
trait BumpsChangeSeq
{
    public static function bootBumpsChangeSeq(): void
    {
        $bump = static function (Model $model): void {
            if (! Triggers::enabled()) {
                $model->setAttribute('change_seq', ChangeSeq::next());
            }
        };
        static::creating($bump);
        static::updating($bump);
        static::deleted(static function (Model $model): void {
            if (Triggers::enabled()) {
                return;
            }
            $seq = ChangeSeq::next();
            /** @tenant-reviewed: the row's own tenant_id and id */
            DB::table($model->getTable())->where('tenant_id', $model->getAttribute('tenant_id'))->where('id', $model->getKey())
                ->update(['change_seq' => $seq]);
            $model->setAttribute('change_seq', $seq);
            $model->syncOriginalAttribute('change_seq');
        });
    }
}
