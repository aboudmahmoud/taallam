<?php

declare(strict_types=1);

namespace Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds raw access to tenant-owned tables that bypasses the tenant guard (03 §5.1 L3):
 * `DB::table('t')` / `->table('t')` and SQL strings passed to `DB::select|insert|update|delete|
 * statement|affectingStatement|unprepared|cursor|scalar` that name a tenant table, plus
 * `withoutGlobalScope(s)` calls. Files with the `@tenant-reviewed` marker are skipped.
 */
final readonly class RawTenantQueryScanner
{
    public const string MARKER = '@tenant-reviewed';

    /**
     * @param  list<string>  $tenantTables
     */
    public function __construct(private array $tenantTables) {}

    /**
     * @param  list<string>  $exclude  absolute paths to skip
     * @return list<string> "file:line: reason"
     */
    public function scanDirectory(string $dir, array $exclude = []): array
    {
        $violations = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            if ($file->getExtension() !== 'php' || in_array($file->getRealPath(), $exclude, true)) {
                continue;
            }
            foreach ($this->scanSource((string) file_get_contents($file->getPathname())) as $violation) {
                $violations[] = $file->getPathname().':'.$violation;
            }
        }

        return $violations;
    }

    /**
     * @return list<string> "line: reason"
     */
    public function scanSource(string $source): array
    {
        if (str_contains($source, self::MARKER)) {
            return [];
        }

        $violations = [];
        foreach (explode("\n", $source) as $i => $line) {
            $number = $i + 1;

            if (preg_match('/withoutGlobalScopes?\s*\(/', $line) === 1) {
                $violations[] = "{$number}: withoutGlobalScope(s) bypasses the tenant scope";
            }

            if (preg_match_all('/(?:(?<![A-Za-z_])DB::|->)table\(\s*[\'"]([A-Za-z0-9_]+)/', $line, $m) > 0) {
                foreach ($m[1] as $table) {
                    if (in_array($table, $this->tenantTables, true)) {
                        $violations[] = "{$number}: raw table() on tenant table {$table}; use TenantDB::table()";
                    }
                }
            }

            if (preg_match('/(?<![A-Za-z_])DB::(select|selectOne|scalar|cursor|insert|update|delete|statement|affectingStatement|unprepared)\s*\(/', $line) === 1) {
                foreach ($this->tenantTables as $table) {
                    if (preg_match('/\b'.preg_quote($table, '/').'\b/', $line) === 1) {
                        $violations[] = "{$number}: raw SQL on tenant table {$table}";
                    }
                }
            }
        }

        return $violations;
    }
}
