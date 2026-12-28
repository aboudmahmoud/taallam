<?php

declare(strict_types=1);

namespace App\Modules\Academic\Imports;

use App\Modules\Academic\AcademicStructure;
use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\Room;
use App\Modules\Academic\Models\StructureNode;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportSession;
use App\Platform\Security\ScopeResolver;

/** CLASSES import (Kotlin `ClassImportHandler`): class sections of one academic year (option academicYearId), located by grade code. */
final readonly class ClassImportHandler implements ImportHandler
{
    public function __construct(private AcademicStructure $structure, private ScopeResolver $scope) {}

    public function entity(): string
    {
        return 'CLASSES';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('gradeCode', 'رمز الصف', 'Grade code', true, 'G1'),
            ImportColumn::of('classCode', 'رمز الفصل', 'Class code', true, 'G1-A'),
            ImportColumn::of('nameAr', 'الاسم بالعربية', 'Name (Arabic)', true, 'الأول أ'),
            ImportColumn::of('nameEn', 'الاسم بالإنجليزية', 'Name (English)', example: 'Grade 1 A'),
            ImportColumn::of('capacity', 'السعة', 'Capacity', example: '30'),
            ImportColumn::of('roomCode', 'رمز القاعة', 'Room code', example: 'R101'),
        ];
    }

    public function open(array $options): ImportSession
    {
        $raw = $options['academicYearId'] ?? null;
        $yearId = is_string($raw) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw) === 1 ? strtolower($raw)
            : throw new DomainProblem('invalid-option', 'academicYearId is required to import classes');
        $year = AcademicYear::query()->find($yearId) ?? throw new DomainProblem('invalid-option', "Academic year {$yearId} not found");
        if ($year->status === 'CLOSED') {
            throw new DomainProblem('year-closed', 'The academic year is closed');
        }
        $this->scope->requireBranch($year->branch_id);

        return new class($this->structure, $year) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seen = [];

            public function __construct(private readonly AcademicStructure $structure, private readonly AcademicYear $year) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['gradeCode', 'classCode', 'nameAr']);
                if (($g = $row->get('gradeCode')) !== null && ! $this->grade($g) instanceof StructureNode) {
                    $errors[] = new ImportError('gradeCode', 'unknown-grade', "Grade {$g} not found");
                }
                if (($c = $row->get('classCode')) !== null) {
                    if (isset($this->seen[strtoupper($c)])) {
                        $errors[] = new ImportError('classCode', 'duplicate-in-file', 'The code appears twice in the file');
                    } else {
                        $this->seen[strtoupper($c)] = true;
                        if (ClassSection::query()->where('academic_year_id', $this->year->id)->where('code', $c)->exists()) {
                            $errors[] = new ImportError('classCode', 'duplicate', "Class {$c} exists");
                        }
                    }
                }
                if (($n = $row->get('capacity')) !== null && (ImportChecks::parseInt($n) ?? 0) < 1) {
                    $errors[] = new ImportError('capacity', 'invalid-number', 'Capacity must be at least 1');
                }
                if (($r = $row->get('roomCode')) !== null && ! $this->room($r) instanceof Room) {
                    $errors[] = new ImportError('roomCode', 'unknown-room', "Room {$r} not found");
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $grade = $this->grade((string) $row->get('gradeCode')) ?? throw new DomainProblem('unknown-grade', 'Grade not found');
                $room = ($r = $row->get('roomCode')) === null ? null : $this->room($r);
                $name = ['ar' => (string) $row->get('nameAr')];
                if (($en = $row->get('nameEn')) !== null) {
                    $name['en'] = $en;
                }
                $c = $this->structure->createClass([
                    'gradeNodeId' => $grade->id, 'academicYearId' => $this->year->id, 'code' => (string) $row->get('classCode'), 'name' => $name,
                    'capacity' => ImportChecks::parseInt($row->get('capacity')), 'homeroomTeacherId' => null, 'roomId' => $room?->id,
                ]);

                return ImportCommitted::created($c->id);
            }

            private function grade(string $code): ?StructureNode
            {
                return StructureNode::query()->where('branch_id', $this->year->branch_id)->where('code', $code)->first();
            }

            private function room(string $code): ?Room
            {
                return Room::query()->where('branch_id', $this->year->branch_id)->get()->first(static fn (Room $r): bool => strcasecmp($r->code, $code) === 0);
            }
        };
    }
}
