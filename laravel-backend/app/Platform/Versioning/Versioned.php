<?php

declare(strict_types=1);

namespace App\Platform\Versioning;

use App\Platform\Http\Problems\StaleVersionProblem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * JPA `@Version` for Eloquent models: every update writes `version = version + 1` with
 * `where version = <version read>`; when no row matches, the row was changed (or removed)
 * by someone else and the save fails with 412 `stale-version`, without changing anything.
 *
 *     $student = Student::query()->findOrFail($id);
 *     $student->checkVersion(Versioning::expected($request));   // If-Match
 *     $student->fill($input)->save();                            // compare-and-set
 *
 * Deletes are not version-checked (they would conflict with SoftDeletes).
 *
 * @phpstan-require-extends Model
 */
trait Versioned
{
    public function getVersionColumn(): string
    {
        return 'version';
    }

    public function currentVersion(): int
    {
        $version = $this->getAttribute($this->getVersionColumn());

        return is_numeric($version) ? (int) $version : 0;
    }

    public function checkVersion(?int $expected): static
    {
        Versioning::check($this->currentVersion(), $expected);

        return $this;
    }

    /**
     * Model::performUpdate() with the compare-and-set on the version column.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirtyForUpdate();

        if (count($dirty) > 0) {
            $column = $this->getVersionColumn();
            $original = $this->getOriginal($column);
            $expected = is_numeric($original) ? (int) $original : 0;
            $dirty[$column] = $expected + 1;

            $affected = $this->setKeysForSaveQuery($query)->where($column, $expected)->update($dirty);
            if ($affected !== 1) {
                throw new StaleVersionProblem;
            }

            $this->setAttribute($column, $expected + 1);
            $this->refreshSavedAttributes();
            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        }

        return true;
    }
}
