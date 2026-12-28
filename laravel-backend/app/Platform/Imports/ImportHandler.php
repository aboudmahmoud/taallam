<?php

declare(strict_types=1);

namespace App\Platform\Imports;

/**
 * Handles one importable entity (ImportEntity in the contract, Kotlin `ImportHandler`). Modules tag their handlers with
 * {@see self::TAG}; the import engine reads the file, calls open() once per run, then validates and commits row by row.
 */
interface ImportHandler
{
    public const string TAG = 'imports.handlers';

    public function entity(): string;

    /** @return list<ImportColumn> */
    public function columns(): array;

    /**
     * Validates run options (e.g. academicYearId) and returns per-run state, so cross-row rules (duplicates) work.
     *
     * @param  array<string, mixed>  $options
     */
    public function open(array $options): ImportSession;
}
