<?php

declare(strict_types=1);

use App\Modules\Reporting\Engine\ReportEngine;
use App\Modules\Reporting\Files\ReportFiles;
use App\Platform\Sheets\Xlsx;
use Illuminate\Support\Facades\File;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Communication\ChatSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| M35 (Kotlin ReportingIT): global search, general export and the report builder, all within the caller's permissions
| and scope.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/**
 * @param  array<string, string>  $auth
 * @param  array<string, mixed>  $job
 */
function reportDownload(array $auth, array $job): string
{
    $t = test();
    $done = $t->getJson("/api/v1/jobs/{$job['id']}", $auth)->assertOk();
    expect($done->json('status'))->toBe('SUCCEEDED', (string) json_encode($done->json()));
    $link = (string) $t->getJson('/api/v1/files/'.$done->json('resultFileId'), $auth)->assertOk()->json('downloadUrl');

    return (string) $t->get($link)->assertOk()->streamedContent();
}

it("keeps search, reports and exports inside the caller's scope", function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('reporting', '+201000003401', $this->otp);
    $owner = $f->s->auth;
    $ahmed = People::createStudent($f->s, 'أحمد عبد الرحمٰن');
    People::enroll($f->s, $ahmed, 'G1-A', $today->subDays(30)->toDateString());
    $fatma = People::createStudent($f->s, 'فاطمة الزهراء', gender: 'FEMALE');
    People::enroll($f->s, $fatma, 'G1-B', $today->subDays(30)->toDateString());
    People::enroll($f->s, People::createStudent($f->s, '=2+5'), 'G1-A', $today->subDays(30)->toDateString());
    $f->guardian($ahmed, '+201034010001', 'والد أحمد');
    $f->assign([$ahmed, $fatma]);
    $teacher = AttendanceClass::staff($f->s, 'المعلم كريم', '+201034010009', true);
    $this->postJson('/api/v1/teaching-assignments', [
        'academicYearId' => $f->s->yearId, 'teacherId' => $teacher, 'subjectId' => $f->s->subjects['MATH'], 'classSectionId' => $f->s->classes['G1-A'],
        'validFrom' => $today->subDays(30)->toDateString(),
    ], $owner)->assertCreated();
    ChatSchool::grant($owner, (string) $this->getJson("/api/v1/staff/{$teacher}", $owner)->assertOk()->json('userId'), 'teacher', 'ASSIGNMENTS', $teacher);
    $token = fn (string $phone): array => ['Authorization' => 'Bearer '.Provisioning::otpToken($f->tenantId, 'reporting', $phone, $this->otp)];
    $teacherAuth = $token('+201034010009');
    $parent = $token('+201034010001');
    $office = AttendanceClass::staff($f->s, 'منى الحسابات', '+201034010008');
    ChatSchool::grant($owner, (string) $this->getJson("/api/v1/staff/{$office}", $owner)->assertOk()->json('userId'), 'accountant', 'BRANCH', $f->s->branchId);
    $accountant = $token('+201034010008');
    $en = ['Accept-Language' => 'en'];

    // ── search ──
    $search = fn (array $auth, string $q, string $more = ''): array => $this->getJson('/api/v1/search?q='.rawurlencode($q).$more, $auth)->assertOk()->json();
    $students = fn (array $auth, string $q): array => array_column($search($auth, $q, '&types=STUDENT'), 'id');
    foreach (['احمد', 'أحمد عبد الرحمن', 'أَحْمَد', 'عبد الرحم'] as $q) {
        expect($students($owner, $q))->toBe([$ahmed], $q);
    }
    foreach (['فاطمه', 'الزهراء'] as $q) {
        expect($students($owner, $q))->toBe([$fatma], $q);
    }
    expect($students($teacherAuth, 'احمد'))->toBe([$ahmed])
        ->and($students($teacherAuth, 'فاطمة'))->toBe([]) // G1-B is not their class
        ->and($students($parent, 'فاطمة'))->toBe([])
        ->and($search($parent, 'كريم', '&types=STAFF'))->toBe([]);
    $mixed = $search($owner, 'أحمد');
    expect(array_column($mixed, 'type'))->toContain('STUDENT', 'GUARDIAN')
        ->and(collect($mixed)->firstWhere('type', 'STUDENT')['deepLink'])->toBe("/students/{$ahmed}");
    $number = (string) FeeSchool::invoicesOf($owner, $ahmed)[0]['number'];
    expect(array_column($search($owner, $number), 'type'))->toBe(['INVOICE'])
        ->and($search($teacherAuth, $number))->toBe([])
        ->and($search($owner, 'رياض', '&types=SUBJECT'))->not->toBe([])
        ->and($search($owner, 'كريم', '&types=STAFF')[0]['subtitle'] ?? null)->toBeString();
    $this->getJson('/api/v1/search?q=%20%25', $owner)->assertStatus(422)->assertJsonPath('code', 'query-too-short');
    $this->getJson('/api/v1/search?q=abc&types=NOPE', $owner)->assertStatus(422)->assertJsonPath('code', 'unknown-type');
    $this->getJson('/api/v1/search?q=abc')->assertUnauthorized();

    // ── sources follow permissions ──
    $sources = fn (array $auth, string $path = '/api/v1/reports/sources'): array => array_column($this->getJson($path, $auth)->assertOk()->json(), 'key');
    expect($sources($owner))->toContain('students', 'staff', 'classes', 'attendance', 'results', 'homework', 'invoices', 'payments', 'tickets')
        ->and($sources($accountant))->toContain('invoices', 'payments')->not->toContain('results');
    $this->getJson('/api/v1/reports/sources', $teacherAuth)->assertForbidden();
    expect($sources($teacherAuth, '/api/v1/exports/sources'))->toContain('students')->not->toContain('invoices')->not->toContain('payments');

    // ── reports ──
    $definition = [
        'name' => ['ar' => 'المتبقي لكل فصل', 'en' => 'Balance per class'], 'source' => 'invoices',
        'columns' => [['field' => 'class'], ['field' => 'number', 'aggregation' => 'COUNT'], ['field' => 'balance', 'aggregation' => 'SUM']],
        'groupBy' => ['class'], 'sort' => [['field' => 'balance_sum', 'dir' => 'DESC']], 'sharedWithRoles' => ['accountant'],
    ];
    $preview = $this->postJson('/api/v1/reports/preview', $definition, $owner)->assertOk();
    expect($preview->json('rows'))->toHaveCount(2)
        ->and(array_sum(array_column($preview->json('rows'), 'number_count')))->toBe(6)
        ->and(array_column($preview->json('rows'), 'balance_sum'))->toBe([3_150_000, 3_150_000])
        ->and($preview->json('totals.balance_sum'))->toBe(6_300_000)
        ->and($preview->json('currency'))->toBe('EGP');
    $id = (string) $this->postJson('/api/v1/reports', $definition, $owner)->assertCreated()->json('id');
    $shared = $this->getJson('/api/v1/reports', $accountant)->assertOk()->json();
    expect($shared)->toHaveCount(1)->and($shared[0]['mine'])->toBeFalse()
        ->and($this->postJson("/api/v1/reports/{$id}/run", [], $accountant)->assertOk()->json('totals.balance_sum'))->toBe(6_300_000);
    // A run may narrow the report: only what is due later than next month.
    $later = $this->postJson("/api/v1/reports/{$id}/run", ['dueOn' => ['op' => 'GT', 'value' => $today->addDays(30)->toDateString()]], $accountant)->assertOk();
    expect($later->json('totals.balance_sum'))->toBe(1_890_000);
    $this->putJson("/api/v1/reports/{$id}", $definition, $accountant)->assertStatus(422)->assertJsonPath('code', 'report-read-only');
    $this->getJson("/api/v1/reports/{$id}", $teacherAuth)->assertForbidden();
    $bad = fn (array $change): string => (string) $this->postJson('/api/v1/reports/preview', [...$definition, ...$change], $owner)->json('code');
    expect($bad(['source' => 'identity.user']))->toBe('unknown-source')
        ->and($bad(['columns' => [['field' => 'class; drop table x']]]))->toBe('invalid-report')
        ->and($bad(['columns' => [['field' => 'number']]]))->toBe('invalid-report') // neither grouped nor aggregated
        ->and($bad(['columns' => [['field' => 'class'], ['field' => 'student', 'aggregation' => 'SUM']]]))->toBe('invalid-report')
        ->and($bad(['filters' => [['field' => 'dueOn', 'op' => 'GTE', 'value' => 'yesterday']]]))->toBe('invalid-report')
        ->and($bad(['filters' => [['field' => 'status', 'op' => 'EQ', 'value' => 'NOPE']]]))->toBe('invalid-report');
    // Arabic text filters forgive hamza and ta marbuta, and dates group by month.
    $byMonth = $this->postJson('/api/v1/reports/preview', [
        'source' => 'invoices', 'columns' => [['field' => 'dueOn.month'], ['field' => 'total', 'aggregation' => 'SUM']], 'groupBy' => ['dueOn.month'],
        'filters' => [['field' => 'student', 'op' => 'CONTAINS', 'value' => 'فاطمه']],
    ], $owner)->assertOk();
    $months = array_column($byMonth->json('rows'), 'dueOn.month');
    $sorted = $months;
    sort($sorted);
    expect($byMonth->json('totals.total_sum'))->toBe(3_150_000)->and($months)->toBe($sorted)
        ->and(array_filter($months, static fn (string $m): bool => preg_match('/^\d{4}-\d{2}$/', $m) !== 1))->toBe([]);

    // Another institution finds, sees and runs nothing of this one.
    $other = Provisioning::provision('reporting-other', '+201000003402');
    $stranger = ['Authorization' => 'Bearer '.Provisioning::otpToken($other->id, 'reporting-other', '+201000003402', $this->otp)];
    expect($search($stranger, 'أحمد عبد'))->toBe([]);
    $this->postJson("/api/v1/reports/{$id}/run", [], $stranger)->assertNotFound();
    expect($this->postJson('/api/v1/reports/preview', $definition, $stranger)->assertOk()->json('rows'))->toBe([]);

    // ── files ──
    $csv = reportDownload($teacherAuth, $this->postJson('/api/v1/exports', ['entity' => 'students', 'format' => 'CSV', 'columns' => ['name', 'gender', 'class']], [...$teacherAuth, ...$en])
        ->assertStatus(202)->assertHeader('Location')->json());
    expect($csv)->toStartWith("\u{FEFF}Student name,Gender,Class\r\n")->toContain('أحمد عبد الرحمٰن,Male')->toContain("'=2+5")->not->toContain('فاطمة');
    $xlsx = reportDownload($accountant, $this->postJson("/api/v1/reports/{$id}/run?format=XLSX", [], [...$accountant, ...$en])->assertStatus(202)->json());
    $rows = Xlsx::read($xlsx, 10);
    $zip = new ZipArchive;
    $path = tempnam(sys_get_temp_dir(), 'rep');
    file_put_contents($path, $xlsx);
    $zip->open($path);
    expect((string) $zip->getFromName('xl/workbook.xml'))->toContain('name="Balance per class"')
        ->and($rows[0][2])->toBe('Total: Balance')
        ->and((float) $rows[3][2])->toBe(63_000.0);
    $zip->close();
    File::delete($path);
    $this->postJson('/api/v1/exports', ['entity' => 'invoices', 'format' => 'CSV'], $teacherAuth)->assertStatus(422)->assertJsonPath('code', 'unknown-source');
    $this->postJson('/api/v1/exports', ['entity' => 'students', 'format' => 'DOCX'], $owner)->assertStatus(422)->assertJsonPath('code', 'unsupported-format');
    $this->postJson('/api/v1/exports', ['entity' => 'students', 'format' => 'CSV'], $parent)->assertForbidden();
    $audit = $this->getJson('/api/v1/audit-events?action=common.export', $owner)->assertOk()->json('items');
    expect(array_map(static fn (array $e): mixed => $e['after']['source'] ?? null, $audit))->toContain('students', 'invoices');

    $renamed = $this->putJson("/api/v1/reports/{$id}", [...$definition, 'sharedWithRoles' => []], [...$owner, 'If-Match' => '"0"'])->assertOk();
    expect($renamed->json('version'))->toBe(1);
    $this->putJson("/api/v1/reports/{$id}", $definition, [...$owner, 'If-Match' => '"0"'])->assertStatus(412);
    $this->getJson("/api/v1/reports/{$id}", $accountant)->assertNotFound();
    $this->deleteJson("/api/v1/reports/{$id}", [], $owner)->assertNoContent();
    expect($this->getJson('/api/v1/reports', $owner)->assertOk()->json())->toBe([]);
});

it('runs every source with all its columns', function (): void {
    $tenant = Provisioning::provision('reporting-all', '+201000003403');
    $owner = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'reporting-all', '+201000003403', $this->otp)];
    foreach ($this->getJson('/api/v1/reports/sources', $owner)->assertOk()->json() as $s) {
        $this->postJson('/api/v1/reports/preview', ['source' => $s['key'], 'columns' => array_map(static fn (array $f): array => ['field' => $f['key']], $s['fields'])], $owner)
            ->assertOk();
    }
});

it('refuses a report of more than 50,000 records', function (): void {
    $engine = new ReflectionClass(ReportEngine::class);
    expect($engine->getConstant('MAX_ROWS'))->toBe(50_000)
        ->and((new ReflectionClass(ReportFiles::class))->getConstant('PDF_ROWS'))->toBe(5_000);
});
