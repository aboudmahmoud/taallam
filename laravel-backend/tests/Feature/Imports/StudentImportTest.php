<?php

declare(strict_types=1);

use App\Modules\Imports\Sheets\Xlsx;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-2.2 (Kotlin StudentImportIT): a 500-row Arabic xlsx with 7 invalid rows; the dry run reports exactly those, the
| commit imports 493 in under 30 s, guardians are de-duplicated by phone and siblings see each other.
*/

uses(RefreshDatabase::class);

const IMPORT_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array<int, string> 0-based data rows made invalid, and the column each one fails on */
function importInvalidRows(): array
{
    return [8 => 'fullNameAr', 48 => 'birthDate', 98 => 'gender', 148 => 'guardianPhone', 198 => 'nationalId', 248 => 'nationalId', 298 => 'classCode'];
}

function importNid(int $i): string
{
    $birth = CarbonImmutable::create(2012 + $i % 8, 1 + $i % 12, 1 + $i % 28);

    return '3'.$birth->format('ymd').'01'.sprintf('%04d', $i).'1';
}

/** @return list<array<string, string|CarbonImmutable|null>> */
function importRows(): array
{
    $rows = [];
    for ($i = 0; $i < 500; $i++) {
        $birth = CarbonImmutable::create(2012 + $i % 8, 1 + $i % 12, 1 + $i % 28);
        $v = [
            'fullNameAr' => 'طالب رقم '.($i + 1).' محمد', 'fullNameEn' => 'Student '.($i + 1),
            // Half the dates are real Excel date cells, half are day-first text.
            'birthDate' => $i % 2 === 0 ? $birth : "{$birth->day}/{$birth->month}/{$birth->year}",
            'gender' => $i % 2 === 0 ? 'ذكر' : 'أنثى', 'nationalId' => importNid($i),
            'classCode' => $i < 150 ? ['G1-A', 'G1-B', 'G1-C', 'G2-A', 'G2-B', 'G2-C'][$i % 6] : null,
            // Two siblings per guardian: phones repeat for i and i+1.
            'guardianName' => 'ولي أمر '.intdiv($i, 2), 'guardianPhone' => '010'.sprintf('%08d', 10_000_000 + intdiv($i, 2)), 'guardianRelation' => $i % 3 === 0 ? 'أم' : 'أب',
        ];
        match ($i) {
            8 => $v['fullNameAr'] = null,
            48 => $v['birthDate'] = '31/02/2015',
            98 => $v['gender'] = 'X',
            148 => $v['guardianPhone'] = '12345',
            198 => $v['nationalId'] = '123',
            248 => $v['nationalId'] = importNid(247),
            298 => $v['classCode'] = 'G9-Z',
            default => null,
        };
        $rows[] = $v;
    }

    return $rows;
}

/** @param list<array<string, string|CarbonImmutable|null>> $rows */
function importXlsx(array $rows): string
{
    // Arabic header labels, as a school would type them.
    $labels = [
        'fullNameAr' => 'الاسم بالعربية', 'fullNameEn' => 'الاسم بالإنجليزية', 'birthDate' => 'تاريخ الميلاد', 'gender' => 'النوع', 'nationalId' => 'الرقم القومي',
        'classCode' => 'رمز الفصل', 'guardianName' => 'اسم ولي الأمر', 'guardianPhone' => 'هاتف ولي الأمر', 'guardianRelation' => 'صلة القرابة',
    ];
    $sheet = [array_map(static fn (string $l): array => ['value' => $l], array_values($labels))];
    foreach ($rows as $r) {
        $sheet[] = array_map(static fn (string $k): array => ['value' => $r[$k]], array_keys($labels));
    }

    return Xlsx::write([['name' => 'الطلاب', 'rtl' => true, 'widths' => [], 'rows' => $sheet]]);
}

/** @param array<string, string> $auth */
function importUpload(array $auth, string $name, string $mime, string $bytes): string
{
    $t = test();
    $ticket = $t->postJson('/api/v1/files', ['fileName' => $name, 'mime' => $mime, 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $auth)->assertCreated();
    $t->call('PUT', $ticket->json('uploadUrl'), [], [], [], $t->transformHeadersToServerVars($auth + ['Content-Type' => $mime]), $bytes)->assertOk();

    return (string) $ticket->json('fileId');
}

/** @param array<string, string> $auth */
function importCountAll(string $path, array $auth): int
{
    $n = 0;
    $cursor = null;
    do {
        $sep = str_contains($path, '?') ? '&' : '?';
        $page = test()->getJson($path.$sep.'limit=200'.($cursor !== null ? "&cursor={$cursor}" : ''), $auth)->assertOk();
        $n += count($page->json('items'));
        $cursor = $page->json('nextCursor');
    } while ($cursor !== null);

    return $n;
}

it('imports a 500-row Arabic sheet: the dry run reports the 7 invalid rows, the commit imports 493', function (): void {
    $tenant = Provisioning::provision('import-alpha', '+201000003001');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'import-alpha', '+201000003001', $this->otp)];
    $s = School::setup($auth, gradeCodes: ['G1', 'G2'], subjectCodes: ['MATH']);
    $data = importRows();
    $fileId = importUpload($auth, 'طلاب.xlsx', IMPORT_XLSX, importXlsx($data));
    $invalid = importInvalidRows();

    $dry = $this->postJson('/api/v1/imports', ['entity' => 'STUDENTS', 'fileId' => $fileId, 'dryRun' => true, 'options' => ['academicYearId' => $s->yearId]], $auth)
        ->assertStatus(202);
    $dryId = (string) $dry->json('id');
    $dry->assertHeader('Location', "/api/v1/jobs/{$dryId}");
    expect($this->getJson("/api/v1/jobs/{$dryId}", $auth)->assertOk()->json('status'))->toBe('SUCCEEDED');
    $report = $this->getJson("/api/v1/imports/{$dryId}/report", $auth)->assertOk()->json();
    expect($report)->toMatchArray(['entity' => 'STUDENTS', 'dryRun' => true, 'total' => 500, 'invalid' => 7, 'valid' => 493, 'committed' => 0]);
    $bad = array_values(array_filter($report['rows'], static fn (array $r): bool => $r['status'] === 'INVALID'));
    expect(array_column($bad, 'row'))->toEqualCanonicalizing(array_map(static fn (int $i): int => $i + 2, array_keys($invalid)));
    foreach ($bad as $r) {
        expect(array_column($r['errors'], 'column'))->toContain($invalid[$r['row'] - 2]);
    }
    // A dry run writes nothing.
    expect(importCountAll('/api/v1/students', $auth))->toBe(0);

    $started = hrtime(true);
    $commit = $this->postJson("/api/v1/imports/{$dryId}/commit", ['skipInvalidRows' => true], $auth)->assertStatus(202);
    $seconds = (hrtime(true) - $started) / 1e9;
    $commitId = (string) $commit->json('id');
    expect($this->getJson("/api/v1/jobs/{$commitId}", $auth)->json('status'))->toBe('SUCCEEDED')
        ->and($seconds)->toBeLessThan(30.0);
    $result = $this->getJson("/api/v1/imports/{$commitId}/report", $auth)->assertOk()->json();
    expect($result['committed'])->toBe(493)->and($result['dryRun'])->toBeFalse();
    // A committed run cannot be committed again.
    $this->postJson("/api/v1/imports/{$commitId}/commit", [], $auth)->assertStatus(422)->assertJsonPath('code', 'already-committed');

    expect(importCountAll('/api/v1/students', $auth))->toBe(493);
    // Guardians are de-duplicated by phone: siblings share one guardian record.
    $phones = [];
    foreach ($data as $i => $row) {
        if (! isset($invalid[$i])) {
            $phones[(string) $row['guardianPhone']] = true;
        }
    }
    expect(importCountAll('/api/v1/guardians', $auth))->toBe(count($phones));
    $enrolled = array_sum(array_column($this->getJson("/api/v1/classes?academicYearId={$s->yearId}", $auth)->assertOk()->json(), 'enrolledCount'));
    expect($enrolled)->toBe(150 - count(array_filter(array_keys($invalid), static fn (int $i): bool => $i < 150)));

    // Siblings appear on each other's profile.
    $items = $this->getJson('/api/v1/students?q=Student%201&limit=200', $auth)->assertOk()->json('items');
    $first = collect($items)->first(static fn (array $i): bool => ($i['fullName']['en'] ?? null) === 'Student 1');
    $profile = $this->getJson("/api/v1/students/{$first['id']}", $auth)->assertOk()->json();
    expect(array_map(static fn (array $sib): ?string => $sib['fullName']['en'] ?? null, $profile['siblings']))->toBe(['Student 2'])
        ->and($profile['nationalIdMasked'])->toStartWith('**********');
});

it('generates templates with labelled headers', function (): void {
    $tenant = Provisioning::provision('import-beta', '+201000003002');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'import-beta', '+201000003002', $this->otp)];
    $res = $this->get('/api/v1/imports/templates/STUDENTS?locale=ar', $auth)->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="students-template.xlsx"');
    $header = array_map(strval(...), Xlsx::read((string) $res->getContent(), 1)[0]);
    expect($header)->toContain('الاسم بالعربية (fullNameAr)', 'هاتف ولي الأمر (guardianPhone)');
    $this->getJson('/api/v1/imports/templates/OPENING_BALANCES', $auth)->assertStatus(422)->assertJsonPath('code', 'import-not-supported');
});

it('rejects an upload that is not really a spreadsheet', function (): void {
    $tenant = Provisioning::provision('import-gamma', '+201000003003');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'import-gamma', '+201000003003', $this->otp)];
    $bytes = 'MZ this is no zip!!';
    $ticket = $this->postJson('/api/v1/files', ['fileName' => 'x.xlsx', 'mime' => IMPORT_XLSX, 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $auth)->assertCreated();
    $this->call('PUT', $ticket->json('uploadUrl'), [], [], [], $this->transformHeadersToServerVars($auth + ['Content-Type' => 'application/octet-stream']), $bytes)
        ->assertStatus(422)->assertJsonPath('code', 'file-rejected');
    expect($this->getJson("/api/v1/files/{$ticket->json('fileId')}", $auth)->assertOk()->json('status'))->toBe('REJECTED');
});

it('validates a whole file before writing when invalid rows are not skipped, and imports guardians, staff, classes and subjects', function (): void {
    $tenant = Provisioning::provision('import-delta', '+201000003004');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'import-delta', '+201000003004', $this->otp)];
    $s = School::setup($auth, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $run = function (string $entity, string $csv, bool $dryRun = false, array $options = []) use ($auth): array {
        $fileId = importUpload($auth, strtolower($entity).'.csv', 'text/csv', $csv);
        $id = (string) $this->postJson('/api/v1/imports', ['entity' => $entity, 'fileId' => $fileId, 'dryRun' => $dryRun, 'options' => $options], $auth)->assertStatus(202)->json('id');

        return [$id, $this->getJson("/api/v1/imports/{$id}/report", $auth)->assertOk()->json()];
    };

    [, $r] = $run('SUBJECTS', "code,nameAr,nameEn,category,color\nSCI,العلوم,Science,أساسية,#1E88E5\nART,الرسم,,نشاط,\nMATH,مكرر,,CORE,\nBAD!,خطأ,,CORE,red\n");
    expect($r)->toMatchArray(['total' => 4, 'valid' => 2, 'invalid' => 2, 'committed' => 2])
        ->and(array_column($r['rows'][3]['errors'], 'column'))->toBe(['code', 'color']);

    // All-or-nothing: one bad row and nothing is written.
    [$dryId, $r] = $run('CLASSES', "gradeCode,classCode,nameAr,capacity\nG1,G1-D,الأول د,25\nG7,G7-A,سابع,20\n", true, ['academicYearId' => $s->yearId]);
    expect($r['invalid'])->toBe(1);
    $strict = (string) $this->postJson("/api/v1/imports/{$dryId}/commit", ['skipInvalidRows' => false], $auth)->assertStatus(202)->json('id');
    expect($this->getJson("/api/v1/imports/{$strict}/report", $auth)->json())->toMatchArray(['committed' => 0, 'invalid' => 1, 'valid' => 1]);
    expect(collect($this->getJson("/api/v1/classes?academicYearId={$s->yearId}", $auth)->json())->pluck('code')->all())->not->toContain('G1-D');
    $this->postJson('/api/v1/imports', ['entity' => 'CLASSES', 'fileId' => importUpload($auth, 'c.csv', 'text/csv', "gradeCode\n")], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-option');

    [, $r] = $run('STAFF', "fullNameAr,jobTitle,phone,subjectCodes,maxWeeklyPeriods\nسارة أحمد,معلمة,01112345678,\"MATH,SCI\",24\nمنى,معلمة,01112345678,,\nعلي,معلم,,PHYS,99\n");
    expect($r)->toMatchArray(['valid' => 1, 'invalid' => 2, 'committed' => 1])
        ->and(array_column($r['rows'][1]['errors'], 'code'))->toBe(['duplicate-in-file'])
        ->and(array_column($r['rows'][2]['errors'], 'column'))->toBe(['maxWeeklyPeriods', 'subjectCodes']);

    $student = $this->postJson('/api/v1/students', ['branchId' => $s->branchId, 'fullName' => ['ar' => 'طالب'], 'birthDate' => '2018-01-01', 'gender' => 'MALE'], $auth)->assertCreated()->json();
    [, $r] = $run('GUARDIANS', "fullNameAr,phone,studentCode,relation\nأم الطالب,01099990000,{$student['studentCode']},أم\nأم الطالب,01099990000,,\nمجهول,01099990001,NOPE,أب\n");
    expect(array_column($r['rows'], 'status'))->toBe(['CREATED', 'UPDATED', 'INVALID'])
        ->and($r['rows'][0]['createdId'])->toBe($r['rows'][1]['createdId'])
        ->and($this->getJson("/api/v1/students/{$student['id']}/guardians", $auth)->assertOk()->json('0.relation'))->toBe('MOTHER');
});
