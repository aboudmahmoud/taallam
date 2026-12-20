<?php

declare(strict_types=1);

namespace App\Platform\Sheets;

use App\Platform\Http\Problems\DomainProblem;
use DateTimeInterface;
use Illuminate\Support\Facades\File;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * Reads the first sheet of an xlsx workbook as text cells and writes simple workbooks (import templates), with the
 * zip and XML extensions only. Reading follows Apache POI's DataFormatter as the Kotlin importer uses it: date cells
 * come back as ISO dates, other numbers in plain notation (phones and national IDs never in scientific notation).
 */
final class Xlsx
{
    /** Built-in number formats that are dates (ECMA-376 §18.8.30). */
    private const array DATE_FORMATS = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];

    /**
     * @param  int  $maxRows  reading stops after this many rows
     * @return list<list<string>> rows of the first sheet from its first row, gaps as empty rows
     */
    public static function read(string $bytes, int $maxRows): array
    {
        $path = self::temp($bytes);
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new DomainProblem('invalid-file', 'The file is not a readable xlsx workbook');
            }
            $workbook = self::entry($zip, 'xl/workbook.xml');
            $sheetPath = self::firstSheetPath($zip, $workbook);
            $date1904 = preg_match('/<workbookPr[^>]*date1904="(1|true)"/', $workbook) === 1;
            $strings = self::sharedStrings($zip);
            $dateStyles = self::dateStyles($zip);

            return self::sheet(self::entry($zip, $sheetPath), $strings, $dateStyles, $date1904, $maxRows);
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable) {
            throw new DomainProblem('invalid-file', 'The file is not a readable xlsx workbook');
        } finally {
            $zip->close();
            File::delete($path);
        }
    }

    /**
     * A workbook of plain sheets. Cell values are strings, numbers or dates (shown as yyyy-mm-dd).
     *
     * @param  list<array{name: string, rtl: bool, widths: list<int>, rows: list<list<array{value: string|int|float|DateTimeInterface|null, style?: 'bold'|'required'}>>}>  $sheets
     */
    public static function write(array $sheets): string
    {
        $path = self::temp('');
        File::delete($path);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .implode('', array_map(static fn (int $i): string => '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>', range(1, count($sheets))))
            .'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'
            .implode('', array_map(static fn (int $i, array $s): string => '<sheet name="'.self::esc(mb_substr($s['name'], 0, 31)).'" sheetId="'.($i + 1).'" r:id="rId'.($i + 1).'"/>', array_keys($sheets), $sheets))
            .'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .implode('', array_map(static fn (int $i): string => '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>', range(1, count($sheets))))
            .'<Relationship Id="rId'.(count($sheets) + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        // Styles: 0 plain, 1 bold, 2 bold on light yellow (required columns), 3 date.
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd"/></numFmts>'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFFFFF99"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
            .'</styleSheet>');
        foreach ($sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet'.($i + 1).'.xml', self::sheetXml($sheet));
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        File::delete($path);

        return $bytes;
    }

    /** @param array{name: string, rtl: bool, widths: list<int>, rows: list<list<array{value: string|int|float|DateTimeInterface|null, style?: 'bold'|'required'}>>} $sheet */
    private static function sheetXml(array $sheet): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"'.($sheet['rtl'] ? ' rightToLeft="1"' : '').'/></sheetViews>';
        if ($sheet['widths'] !== []) {
            $xml .= '<cols>'.implode('', array_map(static fn (int $i, int $w): string => '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$w.'" customWidth="1"/>', array_keys($sheet['widths']), $sheet['widths'])).'</cols>';
        }
        $xml .= '<sheetData>';
        foreach ($sheet['rows'] as $r => $cells) {
            $xml .= '<row r="'.($r + 1).'">';
            foreach ($cells as $c => $cell) {
                $ref = self::column($c).($r + 1);
                $value = $cell['value'];
                $style = match ($cell['style'] ?? null) {
                    'bold' => ' s="1"',
                    'required' => ' s="2"',
                    default => '',
                };
                $xml .= match (true) {
                    $value === null => '',
                    $value instanceof DateTimeInterface => '<c r="'.$ref.'" s="3"><v>'.self::serial($value).'</v></c>',
                    is_int($value), is_float($value) => '<c r="'.$ref.'"'.$style.'><v>'.$value.'</v></c>',
                    default => '<c r="'.$ref.'"'.$style.' t="inlineStr"><is><t xml:space="preserve">'.self::esc($value).'</t></is></c>',
                };
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData></worksheet>';
    }

    private static function column(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26).$name;
        }

        return $name;
    }

    /** Excel's 1900 date system serial of a day. */
    private static function serial(DateTimeInterface $d): int
    {
        return intdiv((int) $d->format('U') + (int) $d->format('Z'), 86400) + 25569;
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function temp(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'taallam-xlsx');
        File::put($path, $bytes);

        return $path;
    }

    private static function entry(ZipArchive $zip, string $name): string
    {
        $content = $zip->getFromName($name);
        if ($content === false) {
            throw new DomainProblem('invalid-file', 'The file is not a readable xlsx workbook');
        }

        return $content;
    }

    private static function firstSheetPath(ZipArchive $zip, string $workbook): string
    {
        if (preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $m) !== 1) {
            throw new DomainProblem('invalid-file', 'The workbook has no sheet');
        }
        $rels = self::entry($zip, 'xl/_rels/workbook.xml.rels');
        foreach (self::elements($rels, 'Relationship') as $attrs) {
            if (($attrs['Id'] ?? null) === $m[1]) {
                $target = $attrs['Target'] ?? '';

                return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
            }
        }
        throw new DomainProblem('invalid-file', 'The workbook has no sheet');
    }

    /** @return list<array<string, string>> attributes of each element named $name */
    private static function elements(string $xml, string $name): array
    {
        $reader = new XMLReader; // XMLReader::fromString() is PHP 8.4
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $out = [];
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $name) {
                $attrs = [];
                while ($reader->moveToNextAttribute()) {
                    $attrs[$reader->name] = $reader->value;
                }
                $out[] = $attrs;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $reader = new XMLReader; // XMLReader::fromString() is PHP 8.4
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $out = [];
        $current = null;
        $inPhonetic = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                match ($reader->localName) {
                    'si' => $current = '',
                    'rPh' => $inPhonetic = ! $reader->isEmptyElement,
                    't' => $current .= $inPhonetic || $reader->isEmptyElement ? '' : $reader->readString(),
                    default => null,
                };
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'si') {
                    $out[] = (string) $current;
                    $current = null;
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = false;
                }
            }
        }

        return $out;
    }

    /** @return array<int, true> indexes of cellXfs that format dates */
    private static function dateStyles(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/styles.xml');
        if ($xml === false) {
            return [];
        }
        $custom = [];
        foreach (self::elements($xml, 'numFmt') as $f) {
            $custom[(int) ($f['numFmtId'] ?? -1)] = self::isDateFormat($f['formatCode'] ?? '');
        }
        $out = [];
        $section = preg_match('/<(?:\w+:)?cellXfs\b[^>]*>(.*?)<\/(?:\w+:)?cellXfs>/s', $xml, $m) === 1 ? $m[1] : '';
        foreach (self::elements('<x>'.$section.'</x>', 'xf') as $i => $xf) {
            $id = (int) ($xf['numFmtId'] ?? 0);
            if (in_array($id, self::DATE_FORMATS, true) || ($custom[$id] ?? false)) {
                $out[$i] = true;
            }
        }

        return $out;
    }

    /** POI's DateUtil.isADateFormat in short: date or time letters outside quoted text, colours and conditions. */
    private static function isDateFormat(string $code): bool
    {
        $s = (string) preg_replace(['/"[^"]*"/', '/\\\\./', '/\[[^\]]*\]/'], '', explode(';', $code)[0]);

        return preg_match('/[dmyhs]/i', $s) === 1 && preg_match('/[#0?]/', $s) !== 1;
    }

    /**
     * @param  list<string>  $strings
     * @param  array<int, true>  $dateStyles
     * @return list<list<string>>
     */
    private static function sheet(string $xml, array $strings, array $dateStyles, bool $date1904, int $maxRows): array
    {
        $reader = new XMLReader; // XMLReader::fromString() is PHP 8.4
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        /** @var array<int, array<int, string>> $rows */
        $rows = [];
        $rowNumber = 0;
        $first = null;
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->localName === 'row') {
                $rowNumber = (int) ($reader->getAttribute('r') ?? ($rowNumber + 1));
                $first ??= $rowNumber;
                $rows[$rowNumber] ??= [];
                if ($rowNumber - $first > $maxRows + 1) {
                    break;
                }
            } elseif ($reader->localName === 'c') {
                $ref = (string) $reader->getAttribute('r');
                $col = preg_match('/^([A-Z]+)/', $ref, $m) === 1 ? self::columnIndex($m[1]) : count($rows[$rowNumber] ?? []);
                $type = $reader->getAttribute('t') ?? 'n';
                $style = (int) ($reader->getAttribute('s') ?? 0);
                $value = null;
                $inline = '';
                if (! $reader->isEmptyElement) {
                    $depth = $reader->depth;
                    while ($reader->read() && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
                        if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'v') {
                            $value = $reader->readString();
                        } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                            $inline .= $reader->readString();
                        }
                    }
                }
                $rows[$rowNumber][$col] = match ($type) {
                    's' => $strings[(int) $value] ?? '',
                    'inlineStr' => $inline,
                    'b' => $value === '1' ? 'TRUE' : 'FALSE',
                    'str', 'e' => (string) $value,
                    default => $value === null || $value === '' ? '' : (isset($dateStyles[$style]) ? self::date((float) $value, $date1904) : self::plain($value)),
                };
            }
        }
        if ($first === null) {
            return [];
        }
        $out = [];
        $last = max(array_keys($rows));
        for ($r = $first; $r <= $last; $r++) {
            $cells = $rows[$r] ?? [];
            $line = [];
            if ($cells !== []) {
                for ($c = 0, $n = max(array_keys($cells)); $c <= $n; $c++) {
                    $line[] = $cells[$c] ?? '';
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function date(float $serial, bool $date1904): string
    {
        $days = (int) floor($serial);
        // The 1900 system counts the non-existent 29 February 1900.
        $unixDays = $date1904 ? $days + 24107 : ($days < 60 ? $days - 25568 : $days - 25569);

        return gmdate('Y-m-d', $unixDays * 86400);
    }

    /** Java's BigDecimal.valueOf(double).stripTrailingZeros().toPlainString() of a stored number. */
    public static function plain(string $stored): string
    {
        $repr = json_encode((float) $stored, JSON_THROW_ON_ERROR);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?E([+-]\d+)$/i', $repr, $m) === 1) {
            $digits = $m[2].$m[3];
            $point = strlen($m[2]) + (int) $m[4];
            if ($point <= 0) {
                $repr = $m[1].'0.'.str_repeat('0', -$point).$digits;
            } elseif ($point >= strlen($digits)) {
                $repr = $m[1].$digits.str_repeat('0', $point - strlen($digits));
            } else {
                $repr = $m[1].substr($digits, 0, $point).'.'.substr($digits, $point);
            }
        }
        if (str_contains($repr, '.')) {
            $repr = rtrim(rtrim($repr, '0'), '.');
        }

        return $repr === '-0' ? '0' : $repr;
    }
}
