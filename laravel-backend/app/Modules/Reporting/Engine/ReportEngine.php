<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Engine;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Reporting\Dataset;
use App\Platform\Reporting\DatasetField;
use App\Platform\Reporting\DatasetQuery;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Throwable;

/**
 * Runs a report over a module's {@see Dataset} (Kotlin `ReportEngine`). The module returns rows in the caller's scope
 * only; this class never builds SQL, so a definition can name nothing but the dataset's own fields. Every DATE field also
 * gets a `.month` field (`2026-12`) for grouping.
 *
 * Text is sorted by code point: PHP here has no intl collator (Kotlin sorts with the caller's locale).
 *
 * @phpstan-import-type Column from ReportSpec
 * @phpstan-import-type Filter from ReportSpec
 *
 * @phpstan-type Table array{columns: list<array{key: string, label: array{ar: string, en: string|null}, type: string}>, rows: list<array<string, mixed>>, totals: array<string, int|float>, currency: string, totalRows: int, truncated: bool, from: string|null, to: string|null}
 */
final class ReportEngine
{
    public const int MAX_ROWS = 50_000;

    public const string MONTH = '.month';

    private const array MEASURES = [DatasetField::NUMBER, DatasetField::MONEY, DatasetField::PERCENT];

    private const array ORDER = ['students', 'staff', 'classes', 'attendance', 'results', 'homework', 'invoices', 'payments', 'tickets'];

    /** @var array<string, Dataset>|null */
    private ?array $datasets = null;

    public function __construct(private readonly Container $app, private readonly TenancyApi $tenancy, private readonly TenantContext $context) {}

    /** @return array<string, Dataset> */
    private function datasets(): array
    {
        if ($this->datasets === null) {
            $all = [];
            /** @var Dataset $d */
            foreach ($this->app->tagged(Dataset::TAG) as $d) {
                if (isset($all[$d->key()])) {
                    throw new LogicException('Two datasets share a key: '.$d->key());
                }
                $all[$d->key()] = $d;
            }
            $rank = static fn (string $k): int => ($i = array_search($k, self::ORDER, true)) === false ? count(self::ORDER) : $i;
            uksort($all, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));
            $this->datasets = $all;
        }

        return $this->datasets;
    }

    /** @return list<array<string, mixed>> contract schema ReportSource */
    public function sources(): array
    {
        $out = [];
        foreach ($this->datasets() as $d) {
            if (! Authz::has($d->permission())) {
                continue;
            }
            $out[] = [
                'key' => $d->key(), 'label' => $d->label(), 'dateField' => $d->dateField(), 'defaultDays' => $d->dateField() === null ? null : $d->defaultDays(),
                'fields' => array_values(array_map(static fn (DatasetField $f): array => [
                    'key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'filterable' => true, 'groupable' => ! in_array($f->type, self::MEASURES, true),
                    'aggregations' => self::aggregationsOf($f->type),
                    'options' => $f->options === [] ? null : array_map(static fn (string $k, array $v): array => ['value' => $k, 'label' => $v], array_keys($f->options), $f->options),
                ], self::fieldsOf($d))),
            ];
        }

        return $out;
    }

    public function canRead(string $source): bool
    {
        $d = $this->datasets()[$source] ?? null;

        return $d !== null && Authz::has($d->permission());
    }

    /** Checks a definition against the fields the caller may use. */
    public function validate(ReportSpec $spec): void
    {
        $fields = self::fieldsOf($this->dataset($spec->source));
        if ($spec->columns === [] || count($spec->columns) > 40) {
            self::bad('columns', 'Choose 1 to 40 columns');
        }
        if (count($spec->filters) > 20) {
            self::bad('filters', 'At most 20 filters');
        }
        if (count($spec->groupBy) > 5 || count($spec->sort) > 5) {
            self::bad('groupBy', 'At most 5 groups and 5 sort keys');
        }
        $grouped = $spec->grouped();
        foreach ($spec->columns as $c) {
            $f = $fields[$c['field']] ?? self::bad('columns', "Unknown column {$c['field']}");
            if ($c['aggregation'] !== null && ! in_array($c['aggregation'], self::aggregationsOf($f->type), true)) {
                self::bad('columns', "{$c['aggregation']} is not available for {$c['field']}");
            }
            if ($grouped && $c['aggregation'] === null && ! in_array($c['field'], $spec->groupBy, true)) {
                self::bad('columns', "{$c['field']} needs an aggregation, or group by it");
            }
        }
        $keys = $spec->keys();
        if (count($keys) !== count(array_unique($keys))) {
            self::bad('columns', 'A column is listed twice');
        }
        foreach ($spec->groupBy as $g) {
            if (in_array(($fields[$g] ?? self::bad('groupBy', "Unknown field {$g}"))->type, self::MEASURES, true)) {
                self::bad('groupBy', "{$g} cannot be grouped");
            }
        }
        foreach ($spec->sort as $s) {
            if (! in_array($s['field'], $keys, true) && ($grouped || ! isset($fields[$s['field']]))) {
                self::bad('sort', "Sort by a column of the report, not {$s['field']}");
            }
        }
        foreach ($spec->filters as $f) {
            self::matcher($f, $fields[$f['field']] ?? self::bad('filters', "Unknown field {$f['field']}"));
        }
    }

    /** @return Table */
    public function run(ReportSpec $spec): array
    {
        $this->validate($spec);
        $d = $this->dataset($spec->source);
        $fields = self::fieldsOf($d);
        $ctx = $this->context->require();
        $settings = $this->tenancy->tenantInfo($ctx->requireTenant())?->settings;
        $range = $d->dateField() === null ? null
            : $this->dateRange(array_values(array_filter($spec->filters, static fn (array $f): bool => $f['field'] === $d->dateField())), $d->defaultDays(), $settings->timeZone ?? 'Africa/Cairo');
        $epoch = CarbonImmutable::parse('1970-01-01');
        $raw = $d->rows(new DatasetQuery($range[0] ?? $epoch, $range[1] ?? $epoch, self::MAX_ROWS));
        if (count($raw) > self::MAX_ROWS) {
            throw new DomainProblem('report-too-large', 'More than '.self::MAX_ROWS.' records match; narrow the dates', ['maxRows' => self::MAX_ROWS]);
        }

        $locale = $ctx->locale;
        $used = array_values(array_unique([
            ...array_column($spec->columns, 'field'), ...$spec->groupBy,
            ...array_filter(array_column($spec->sort, 'field'), static fn (string $f): bool => isset($fields[$f])), ...array_column($spec->filters, 'field'),
        ]));
        $tests = array_map(static fn (array $f): array => [$f['field'], self::matcher($f, $fields[$f['field']])], $spec->filters);
        $kept = [];
        foreach ($raw as $r) {
            $row = [];
            foreach ($used as $k) {
                $row[$k] = self::value($r, $k, $locale);
            }
            foreach ($tests as [$k, $test]) {
                if (! $test($row[$k])) {
                    continue 2;
                }
            }
            $kept[] = $row;
        }

        // Each line keeps the record it came from, so a list can be sorted by a field it does not show.
        $lines = [];
        if (! $spec->grouped()) {
            foreach ($kept as $r) {
                $line = [];
                foreach ($spec->columns as $c) {
                    $line[ReportSpec::key($c)] = $r[$c['field']];
                }
                $lines[] = [$line, $r];
            }
        } else {
            $groups = [];
            if ($spec->groupBy === []) {
                $groups[] = $kept;
            } else {
                foreach ($kept as $r) {
                    $groups[(string) json_encode(array_map(static fn (string $g): mixed => $r[$g], $spec->groupBy))][] = $r;
                }
            }
            foreach ($groups as $group) {
                $line = [];
                foreach ($spec->columns as $c) {
                    $line[ReportSpec::key($c)] = $c['aggregation'] === null ? ($group[0][$c['field']] ?? null)
                        : self::aggregate($c['aggregation'], array_column($group, $c['field']), $fields[$c['field']]->type);
                }
                $lines[] = [$line, []];
            }
        }
        $keys = $spec->keys();
        $order = $spec->sort !== [] ? $spec->sort
            : array_map(static fn (string $g): array => ['field' => $g, 'dir' => 'ASC'], array_values(array_filter($spec->groupBy, static fn (string $g): bool => in_array($g, $keys, true))));
        if ($order !== []) {
            usort($lines, static function (array $a, array $b) use ($order): int {
                foreach ($order as $s) {
                    $of = static fn (array $x): mixed => array_key_exists($s['field'], $x[0]) ? $x[0][$s['field']] : ($x[1][$s['field']] ?? null);
                    $c = self::compare($of($a), $of($b), $s['dir']);
                    if ($c !== 0) {
                        return $c;
                    }
                }

                return 0;
            });
        }

        $columns = [];
        $codes = [];
        foreach ($spec->columns as $c) {
            $f = $fields[$c['field']];
            $type = match (true) {
                $c['aggregation'] === 'COUNT' => DatasetField::NUMBER,
                $f->type === DatasetField::ENUM => DatasetField::STRING,
                default => $f->type,
            };
            $columns[] = ['key' => ReportSpec::key($c), 'label' => $c['aggregation'] === null ? $f->label : self::label($c['aggregation'], $f->label), 'type' => $type];
            if ($c['aggregation'] === null && $f->options !== []) {
                $codes[ReportSpec::key($c)] = $f->options;
            }
        }
        $rows = [];
        foreach ($lines as [$line]) {
            foreach ($codes as $k => $options) {
                $v = $line[$k];
                if (is_string($v) && isset($options[$v])) {
                    $line[$k] = self::inLocale($options[$v], $locale);
                }
            }
            $rows[] = $line;
        }
        $totals = [];
        foreach ($spec->columns as $c) {
            $type = $fields[$c['field']]->type;
            if ($c['aggregation'] === 'SUM' || $c['aggregation'] === 'COUNT' || ($c['aggregation'] === null && $type === DatasetField::MONEY)) {
                $k = ReportSpec::key($c);
                $totals[$k] = self::total(array_column($rows, $k), $c['aggregation'] === 'COUNT' || $type === DatasetField::MONEY);
            }
        }

        return [
            'columns' => $columns, 'rows' => $rows, 'totals' => $totals, 'currency' => $settings->currency ?? 'EGP', 'totalRows' => count($rows), 'truncated' => false,
            'from' => $range === null ? null : $range[0]->toDateString(), 'to' => $range === null ? null : $range[1]->toDateString(),
        ];
    }

    /** @param  array<string, mixed>  $r */
    private static function value(array $r, string $key, string $locale): mixed
    {
        if (str_ends_with($key, self::MONTH)) {
            $v = $r[substr($key, 0, -strlen(self::MONTH))] ?? null;

            return $v === null ? null : substr((string) $v, 0, 7);
        }
        $v = $r[$key] ?? null;

        return is_array($v) ? self::inLocale($v, $locale) : $v;
    }

    /** @param  array<array-key, mixed>  $text */
    private static function inLocale(array $text, string $locale): string
    {
        $ar = $text['ar'] ?? '';
        $en = $text['en'] ?? null;

        return (string) ($locale === 'en' && is_string($en) && $en !== '' ? $en : $ar);
    }

    private function dataset(string $key): Dataset
    {
        $d = $this->datasets()[$key] ?? null;
        if ($d === null || ! Authz::has($d->permission())) {
            throw new DomainProblem('unknown-source', 'There is no such data source, or you may not read it', ['field' => 'source']);
        }

        return $d;
    }

    /** @return array<string, DatasetField> */
    private static function fieldsOf(Dataset $d): array
    {
        $out = [];
        foreach ($d->fields() as $f) {
            if ($f->permission !== null && ! Authz::has($f->permission)) {
                continue;
            }
            $out[$f->key] = $f;
            if ($f->type === DatasetField::DATE) {
                $en = $f->label['en'] ?? null;
                $out[$f->key.self::MONTH] = new DatasetField($f->key.self::MONTH, ['ar' => 'شهر: '.$f->label['ar'], 'en' => $en === null ? null : "Month: {$en}"]);
            }
        }

        return $out;
    }

    /**
     * The days to read: what the filters say; an open start goes back `defaultDays`, an open end takes everything later.
     *
     * @param  list<Filter>  $filters
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function dateRange(array $filters, int $defaultDays, string $zone): array
    {
        $starts = [];
        $ends = [];
        foreach ($filters as $f) {
            switch ($f['op']) {
                case 'EQ':
                    $starts[] = $ends[] = self::date($f['value']);
                    break;
                case 'GT':
                case 'GTE':
                    $starts[] = self::date($f['value']);
                    break;
                case 'LT':
                case 'LTE':
                    $ends[] = self::date($f['value']);
                    break;
                case 'BETWEEN':
                    [$a, $b] = self::pair($f);
                    $starts[] = self::date($a);
                    $ends[] = self::date($b);
                    break;
                case 'IN':
                    $days = array_map(self::date(...), self::list($f));
                    $starts[] = min($days);
                    $ends[] = max($days);
                    break;
            }
        }
        try {
            $today = CarbonImmutable::instance(Instant::now())->setTimezone($zone)->startOfDay();
        } catch (Throwable) {
            $today = CarbonImmutable::instance(Instant::now())->setTimezone('Africa/Cairo')->startOfDay();
        }
        $today = CarbonImmutable::parse($today->toDateString());
        $to = $ends === [] ? null : CarbonImmutable::parse(min($ends));

        return [
            $starts === [] ? ($to === null || $to->gt($today) ? $today : $to)->subDays($defaultDays) : CarbonImmutable::parse(max($starts)),
            $to ?? $today->addYear(),
        ];
    }

    /**
     * A test for one filter, comparing values as the field's type: text folded as in search, codes upper case, dates as
     * `Y-m-d`, numbers as numbers. A record without a value matches nothing but NE.
     *
     * @param  Filter  $f
     * @return Closure(mixed): bool
     */
    private static function matcher(array $f, DatasetField $field): Closure
    {
        if ($f['value'] === null) {
            self::bad('filters', "{$f['field']}: a value is needed");
        }
        $typed = static function (mixed $v) use ($f, $field): string|float {
            switch ($field->type) {
                case DatasetField::STRING:
                    return self::fold(is_scalar($v) ? (string) $v : '');
                case DatasetField::ENUM:
                    $s = strtoupper(is_scalar($v) ? (string) $v : '');
                    if (! isset($field->options[$s])) {
                        self::bad('filters', "{$f['field']}: unknown value {$s}");
                    }

                    return $s;
                case DatasetField::DATE:
                    return self::date($v);
                default:
                    $s = is_scalar($v) ? trim((string) $v) : '';
                    if (! is_numeric($s)) {
                        self::bad('filters', "{$f['field']}: {$s} is not a number");
                    }

                    return (float) $s;
            }
        };
        $stored = static fn (mixed $v): string|float|null => match (true) {
            $v === null => null,
            $field->type === DatasetField::STRING => self::fold(is_scalar($v) ? (string) $v : ''),
            in_array($field->type, self::MEASURES, true) => is_numeric($v) ? (float) $v : null,
            default => is_scalar($v) ? (string) $v : null,
        };
        $cmp = static function (mixed $v, string|float $x) use ($stored): ?int {
            $s = $stored($v);

            return $s === null ? null : (is_float($x) ? ((float) $s <=> $x) : strcmp((string) $s, $x));
        };
        $test = static fn (string|float $x, Closure $ok): Closure => static function (mixed $v) use ($cmp, $x, $ok): bool {
            $c = $cmp($v, $x);

            return $c !== null && $ok($c);
        };

        switch ($f['op']) {
            case 'EQ':
                return $test($typed($f['value']), static fn (int $c): bool => $c === 0);
            case 'NE':
                $x = $typed($f['value']);

                return static fn (mixed $v): bool => $cmp($v, $x) !== 0;
            case 'GT':
                return $test($typed($f['value']), static fn (int $c): bool => $c > 0);
            case 'GTE':
                return $test($typed($f['value']), static fn (int $c): bool => $c >= 0);
            case 'LT':
                return $test($typed($f['value']), static fn (int $c): bool => $c < 0);
            case 'LTE':
                return $test($typed($f['value']), static fn (int $c): bool => $c <= 0);
            case 'IN':
                $xs = array_map($typed, self::list($f));

                return static fn (mixed $v): bool => array_any($xs, fn ($x): bool => $cmp($v, $x) === 0);
            case 'BETWEEN':
                [$a, $b] = self::pair($f);
                $low = $test($typed($a), static fn (int $c): bool => $c >= 0);
                $high = $test($typed($b), static fn (int $c): bool => $c <= 0);

                return static fn (mixed $v): bool => $low($v) && $high($v);
            default: // CONTAINS
                if ($field->type !== DatasetField::STRING) {
                    self::bad('filters', "{$f['field']}: contains works on text only");
                }
                $x = (string) $typed($f['value']);

                return static function (mixed $v) use ($stored, $x): bool {
                    $s = $stored($v);

                    return $s !== null && str_contains((string) $s, $x);
                };
        }
    }

    /** Kotlin `SearchText.normalize`: no tashkeel or tatweel, one form of alef, ya and ta marbuta, Western digits. */
    public static function fold(string $s): string
    {
        $s = (string) preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', mb_strtolower($s, 'UTF-8'));
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);

        return trim((string) preg_replace('/[-_\/\\\\.,:;()+#"\'{}<>|&!*@%=?،؛؟\[\]\s]+/u', ' ', $s));
    }

    private static function date(mixed $v): string
    {
        $s = is_scalar($v) ? (string) $v : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) !== 1 || CarbonImmutable::createFromFormat('!Y-m-d', $s)?->toDateString() !== $s) {
            self::bad('filters', "{$s} is not a date (YYYY-MM-DD)");
        }

        return $s;
    }

    /**
     * @param  Filter  $f
     * @return non-empty-list<mixed>
     */
    private static function list(array $f): array
    {
        $v = $f['value'];
        if (! is_array($v) || ! array_is_list($v) || $v === [] || count($v) > 200) {
            self::bad('filters', "{$f['field']}: give a list of 1 to 200 values");
        }

        return $v;
    }

    /**
     * @param  Filter  $f
     * @return array{0: mixed, 1: mixed}
     */
    private static function pair(array $f): array
    {
        $v = $f['value'];
        if (! is_array($v) || ! array_is_list($v) || count($v) !== 2) {
            self::bad('filters', "{$f['field']}: give two values");
        }

        return [$v[0], $v[1]];
    }

    /** @param  list<mixed>  $values */
    private static function aggregate(string $a, array $values, string $type): mixed
    {
        $present = array_values(array_filter($values, static fn (mixed $v): bool => $v !== null));
        if ($a === 'COUNT') {
            return count($present);
        }
        if ($present === []) {
            return null;
        }
        if ($type === DatasetField::DATE) {
            $days = array_map(strval(...), $present);

            return $a === 'MIN' ? min($days) : max($days);
        }
        $whole = array_filter($present, static fn (mixed $v): bool => ! is_int($v)) === [];
        $numbers = array_map(static fn (mixed $v): float => (float) $v, $present);
        $r = match ($a) {
            'SUM' => array_sum($numbers),
            'AVG' => round(array_sum($numbers) / count($numbers), 2),
            'MIN' => min($numbers),
            default => max($numbers),
        };
        if ($type === DatasetField::MONEY) {
            return (int) round($r);
        }

        return $whole && $a !== 'AVG' ? (int) $r : $r;
    }

    /** @param  list<mixed>  $values */
    private static function total(array $values, bool $whole): int|float
    {
        $sum = 0.0;
        $ints = true;
        foreach ($values as $v) {
            if ($v !== null) {
                $sum += (float) $v;
                $ints = $ints && is_int($v);
            }
        }

        return $whole || $ints ? (int) round($sum) : $sum;
    }

    /** Blanks come last in both directions. */
    private static function compare(mixed $a, mixed $b, string $dir): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 1 : 0) - ($b === null ? 1 : 0);
        }
        $c = (is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) ? $a <=> $b : strcmp(is_scalar($a) ? (string) $a : '', is_scalar($b) ? (string) $b : '');

        return $dir === 'DESC' ? -$c : $c;
    }

    /**
     * @param  array{ar: string, en: string|null}  $l
     * @return array{ar: string, en: string|null}
     */
    private static function label(string $a, array $l): array
    {
        [$ar, $en] = match ($a) {
            'COUNT' => ['عدد', 'Count'],
            'SUM' => ['مجموع', 'Total'],
            'AVG' => ['متوسط', 'Average'],
            'MIN' => ['أقل', 'Lowest'],
            default => ['أعلى', 'Highest'],
        };

        return ['ar' => "{$ar}: {$l['ar']}", 'en' => $l['en'] === null ? null : "{$en}: {$l['en']}"];
    }

    /** @return list<string> */
    private static function aggregationsOf(string $type): array
    {
        return match ($type) {
            DatasetField::NUMBER, DatasetField::MONEY => ReportSpec::AGGREGATIONS,
            DatasetField::PERCENT => ['AVG', 'MIN', 'MAX', 'COUNT'],
            DatasetField::DATE => ['MIN', 'MAX', 'COUNT'],
            default => ['COUNT'],
        };
    }

    private static function bad(string $field, string $message): never
    {
        throw new DomainProblem('invalid-report', $message, ['field' => $field]);
    }
}
