<?php

declare(strict_types=1);

namespace App\Modules\Imports\Sheets;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportRow;
use App\Platform\Sheets\Xlsx;

/** Reads the first sheet of an xlsx file or a UTF-8 CSV into rows keyed by column key (Kotlin `SheetReader`). */
final class SheetReader
{
    public const int MAX_ROWS = 20_000;

    /**
     * @param  list<ImportColumn>  $columns
     * @return list<ImportRow>
     */
    public static function read(string $bytes, string $mime, array $columns): array
    {
        $raw = $mime === 'text/csv' ? self::readCsv($bytes) : Xlsx::read($bytes, self::MAX_ROWS);
        if ($raw === []) {
            throw new DomainProblem('empty-file', 'The file has no header row');
        }
        $keys = array_map(static fn (string $h): ?string => self::resolve(trim($h), $columns), $raw[0]);
        $present = array_filter($keys, static fn (?string $k): bool => $k !== null);
        $missing = array_values(array_diff(
            array_map(static fn (ImportColumn $c): string => $c->key, array_filter($columns, static fn (ImportColumn $c): bool => $c->required)),
            $present,
        ));
        if ($missing !== []) {
            throw new DomainProblem('missing-columns', 'Required columns are missing: '.implode(', ', $missing));
        }
        $rows = [];
        foreach (array_slice($raw, 1) as $i => $cells) {
            $values = [];
            foreach ($keys as $c => $key) {
                $value = trim($cells[$c] ?? '');
                if ($key !== null && $value !== '') {
                    $values[$key] = $value;
                }
            }
            if ($values !== []) {
                $rows[] = new ImportRow($i + 2, $values);
            }
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new DomainProblem('too-many-rows', 'At most '.self::MAX_ROWS.' rows per file');
        }

        return $rows;
    }

    /**
     * A header matches a column by key, Arabic or English label, or "label (key)" as written by the template.
     *
     * @param  list<ImportColumn>  $columns
     */
    private static function resolve(string $header, array $columns): ?string
    {
        $inParens = preg_match('/\(([A-Za-z0-9_]+)\)\s*$/', $header, $m) === 1 ? strtolower($m[1]) : null;
        $h = mb_strtolower($header);
        foreach ($columns as $c) {
            if (strtolower($c->key) === $inParens || strtolower($c->key) === $h || trim($c->label['ar']) === $header
                || ($c->label['en'] !== null && trim(mb_strtolower($c->label['en'])) === $h)) {
                return $c->key;
            }
        }

        return null;
    }

    /**
     * RFC 4180 CSV (quoted fields, doubled quotes, CRLF), comma or semicolon separated, optional UTF-8 BOM.
     *
     * @return list<list<string>>
     */
    public static function readCsv(string $bytes): array
    {
        $text = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;
        $firstLine = strstr($text, "\n", true);
        $firstLine = $firstLine === false ? $text : $firstLine;
        $sep = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $rows = [];
        $row = [];
        $field = '';
        $quoted = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($quoted) {
                if ($c === '"') {
                    if ($i + 1 < $length && $text[$i + 1] === '"') {
                        $field .= '"';
                        $i++;
                    } else {
                        $quoted = false;
                    }
                } else {
                    $field .= $c;
                }
            } elseif ($c === '"') {
                $quoted = true;
            } elseif ($c === $sep) {
                $row[] = $field;
                $field = '';
            } elseif ($c === "\n") {
                $row[] = $field;
                $field = '';
                $rows[] = $row;
                $row = [];
            } elseif ($c !== "\r") {
                $field .= $c;
            }
        }
        if ($field !== '' || $row !== []) {
            $row[] = $field;
            $rows[] = $row;
        }

        return $rows;
    }
}
