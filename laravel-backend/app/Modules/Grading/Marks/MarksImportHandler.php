<?php

declare(strict_types=1);

namespace App\Modules\Grading\Marks;

use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Support\Num;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Imports\ImportSession;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

/** Excel/CSV import of one assessment's marks (entity MARKS, option `assessmentId`; Kotlin `MarksImportHandler`): student code, mark or ABS/EXC/CHEAT, comment. */
final readonly class MarksImportHandler implements ImportHandler
{
    public function __construct(private MarkService $service, private PeopleApi $people) {}

    public function entity(): string
    {
        return 'MARKS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('studentCode', 'كود الطالب', 'Student code', true, 'S-0001'),
            ImportColumn::of('mark', 'الدرجة أو غ/ع (غياب، عذر)', 'Mark or ABS/EXC/CHEAT', true, '17.5'),
            ImportColumn::of('comment', 'ملاحظة', 'Comment'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $id = $options['assessmentId'] ?? null;
        if (! is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw new DomainProblem('assessment-required', 'Choose the assessment to import into');
        }
        $a = $this->service->load(strtolower($id));
        if (! MarkService::editable($a)) {
            throw new ConflictProblem('batch-locked', 'These marks cannot be edited');
        }
        $roster = array_flip($this->service->roster($a));
        $max = BigDecimal::of($a->max_marks);
        $people = $this->people;

        return new class($a->id, $roster, $max, $people) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seen = [];

            /** @param array<string, int> $roster */
            public function __construct(private readonly string $assessmentId, private array $roster, private readonly BigDecimal $max, private readonly PeopleApi $people) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['studentCode', 'mark']);
                $code = $row->get('studentCode');
                $student = $code === null ? null : $this->people->studentIdByCode(trim($code));
                if ($code !== null && ($student === null || ! isset($this->roster[$student]))) {
                    $errors[] = new ImportError('studentCode', 'not-in-class', 'The student is not in this class');
                }
                if ($student !== null) {
                    if (isset($this->seen[$student])) {
                        $errors[] = new ImportError('studentCode', 'duplicate', 'The student appears twice');
                    }
                    $this->seen[$student] = true;
                }
                $raw = $row->get('mark');
                if ($raw !== null && MarksImportHandler::parse($raw, $this->max) === null) {
                    $errors[] = new ImportError('mark', 'invalid', "A number from 0 to {$this->max}, or ABS / EXC / CHEAT");
                }
                if (mb_strlen($row->get('comment') ?? '') > 500) {
                    $errors[] = new ImportError('comment', 'too-long', 'At most 500 characters');
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $student = (string) $this->people->studentIdByCode(trim((string) $row->get('studentCode')));
                [$value, $special] = MarksImportHandler::parse((string) $row->get('mark'), $this->max) ?? [null, null];
                $m = Mark::query()->where('assessment_id', $this->assessmentId)->where('student_id', $student)->lockForUpdate()->first();
                $target = $m ?? new Mark(['assessment_id' => $this->assessmentId, 'student_id' => $student]);
                $target->value = $value === null ? null : (string) $value;
                $target->special = $special;
                $comment = trim($row->get('comment') ?? '');
                $target->comment = $comment !== '' ? $comment : $target->comment;
                $target->source = 'IMPORT';
                $target->save();

                return new ImportCommitted($m === null ? ImportRowOutcome::Created : ImportRowOutcome::Updated, $target->id);
            }
        };
    }

    /**
     * A mark in the sheet: a number (Arabic digits and comma decimals allowed) or a special mark in English or Arabic.
     *
     * @return array{0: BigDecimal|null, 1: string|null}|null
     */
    public static function parse(string $raw, BigDecimal $max): ?array
    {
        $t = str_replace(['٫', ','], '.', trim(ImportChecks::latinDigits($raw)));
        $special = match (mb_strtoupper($t)) {
            'ABS', 'غ', 'غائب', 'غياب' => 'ABS',
            'EXC', 'ع', 'عذر', 'معذور' => 'EXC',
            'CHEAT', 'غش' => 'CHEAT',
            default => null,
        };
        if ($special !== null) {
            return [null, $special];
        }
        if (preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $t) !== 1) {
            return null;
        }
        try {
            $v = BigDecimal::of($t);
        } catch (MathException) {
            return null;
        }
        if ($v->isNegative() || $v->isGreaterThan($max) || Num::places($v) > 2) {
            return null;
        }

        return [$v->toScale(2, RoundingMode::HalfUp), null];
    }
}
