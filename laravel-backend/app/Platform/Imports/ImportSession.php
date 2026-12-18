<?php

declare(strict_types=1);

namespace App\Platform\Imports;

interface ImportSession
{
    /**
     * All problems of the row; none means the row can be committed. Must not write.
     *
     * @return list<ImportError>
     */
    public function validate(ImportRow $row): array;

    /** Writes the row. Runs inside a transaction in the caller's tenant; throwing skips the row. */
    public function commit(ImportRow $row): ImportCommitted;
}
