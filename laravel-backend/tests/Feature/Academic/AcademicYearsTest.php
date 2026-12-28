<?php

declare(strict_types=1);

use App\Modules\Academic\Api\RolloverCommand;
use App\Modules\Academic\Api\RolloverRunner;
use App\Modules\Academic\Seeding\AcademicSeeder;
use App\Platform\Jobs\JobService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Jobs\ExampleWork;
use Tests\Support\Grading\GradingClass;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array{0: array<string, string>, 1: string} owner header and the main branch id */
function yearsOwner(string $code, string $phone): array
{
    $tenant = Provisioning::provision($code, $phone);
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, test()->otp)];

    return [$auth, test()->getJson('/api/v1/branches', $auth)->json('0.id')];
}

it('creates years, keeps one active per branch and refuses overlaps', function (): void {
    [$owner, $branch] = yearsOwner('years-alpha', '+201000003001');

    $first = $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => '2026/2027'], 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30'], $owner)
        ->assertCreated();
    expect($first->json())->toBe([
        'id' => $first->json('id'), 'branchId' => $branch, 'name' => ['ar' => '2026/2027', 'en' => null], 'startsOn' => '2026-09-01',
        'endsOn' => '2027-06-30', 'status' => 'PLANNED', 'version' => 0,
    ]);
    $next = $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => '2027/2028', 'en' => '2027/2028'], 'startsOn' => '2027-09-01', 'endsOn' => '2028-06-30'], $owner)
        ->assertCreated()->json('id');
    $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => 'x'], 'startsOn' => '2027-05-01', 'endsOn' => '2027-12-30'], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'year-overlap');
    $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => 'x'], 'startsOn' => '2030-05-01', 'endsOn' => '2030-05-01'], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-dates');
    $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['en' => 'x'], 'startsOn' => '2030-05-01', 'endsOn' => '2030-06-01'], $owner)
        ->assertStatus(400)->assertJsonPath('code', 'malformed-body');
    $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => 'x'], 'startsOn' => '2030-02-30', 'endsOn' => '2030-06-01'], $owner)
        ->assertStatus(400);
    $this->postJson('/api/v1/academic-years', ['branchId' => '0190a4c2-0000-7000-8000-000000000001', 'name' => ['ar' => 'x'], 'startsOn' => '2030-01-01', 'endsOn' => '2030-06-01'], $owner)
        ->assertNotFound();

    $this->postJson("/api/v1/academic-years/{$first->json('id')}/activate", [], $owner)->assertOk()->assertJsonPath('status', 'ACTIVE');
    $this->postJson("/api/v1/academic-years/{$next}/activate", [], $owner)->assertOk()->assertJsonPath('status', 'ACTIVE');
    $statuses = collect($this->getJson('/api/v1/academic-years', $owner)->assertOk()->json())->pluck('status', 'id')->all();
    expect($statuses)->toBe([$next => 'ACTIVE', $first->json('id') => 'CLOSED']);
    $this->postJson("/api/v1/academic-years/{$first->json('id')}/activate", [], $owner)->assertStatus(409)->assertJsonPath('code', 'year-closed');
    expect($this->getJson("/api/v1/academic-years?branchId={$branch}", $owner)->json())->toHaveCount(2)
        ->and(DB::table('audit_audit_event')->where('action', 'academic.year.activate')->count())->toBe(2);
});

it('replaces terms and adds grading periods inside them', function (): void {
    [$owner, $branch] = yearsOwner('years-beta', '+201000003002');
    $year = $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => 'س'], 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30'], $owner)->json('id');

    $terms = $this->putJson("/api/v1/academic-years/{$year}/terms", [
        ['name' => ['ar' => 'ب'], 'ordinal' => 2, 'startsOn' => '2027-02-01', 'endsOn' => '2027-06-30'],
        ['name' => ['ar' => 'أ', 'en' => 'T1'], 'ordinal' => 1, 'startsOn' => '2026-09-01', 'endsOn' => '2027-01-20'],
    ], $owner)->assertOk()->json();
    expect(array_column($terms, 'ordinal'))->toBe([1, 2])
        ->and(array_keys($terms[0]))->toBe(['id', 'name', 'ordinal', 'startsOn', 'endsOn']);

    $overlap = [
        ['name' => ['ar' => 'أ'], 'ordinal' => 1, 'startsOn' => '2026-09-01', 'endsOn' => '2027-01-31'],
        ['name' => ['ar' => 'ب'], 'ordinal' => 2, 'startsOn' => '2027-01-15', 'endsOn' => '2027-06-30'],
    ];
    $this->putJson("/api/v1/academic-years/{$year}/terms", $overlap, $owner)->assertStatus(422)->assertJsonPath('code', 'term-overlap');
    $this->putJson("/api/v1/academic-years/{$year}/terms", [['name' => ['ar' => 'أ'], 'ordinal' => 1, 'startsOn' => '2026-08-01', 'endsOn' => '2026-12-31']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'outside-year');
    $this->putJson("/api/v1/academic-years/{$year}/terms", [$overlap[0], ['name' => ['ar' => 'ج'], 'ordinal' => 1, 'startsOn' => '2027-02-01', 'endsOn' => '2027-03-01']], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'duplicate-ordinal');

    $period = $this->postJson("/api/v1/academic-years/{$year}/grading-periods", ['termId' => $terms[0]['id'], 'kind' => 'MONTH', 'name' => ['ar' => 'شهر 9'], 'startsOn' => '2026-09-01', 'endsOn' => '2026-09-30'], $owner)
        ->assertCreated();
    expect(array_keys($period->json()))->toBe(['id', 'termId', 'kind', 'name', 'startsOn', 'endsOn']);
    $this->postJson("/api/v1/academic-years/{$year}/grading-periods", ['termId' => $terms[0]['id'], 'kind' => 'MONTH', 'name' => ['ar' => 'x'], 'startsOn' => '2027-01-15', 'endsOn' => '2027-02-15'], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'outside-term');
    $this->postJson("/api/v1/academic-years/{$year}/grading-periods", ['kind' => 'WEEK', 'name' => ['ar' => 'x'], 'startsOn' => '2027-01-15', 'endsOn' => '2027-02-15'], $owner)
        ->assertStatus(400);
    $this->postJson("/api/v1/academic-years/{$year}/grading-periods", ['kind' => 'YEAR', 'name' => ['ar' => 'السنة'], 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30'], $owner)
        ->assertCreated()->assertJsonPath('termId', null);
    expect($this->getJson("/api/v1/academic-years/{$year}/grading-periods", $owner)->assertOk()->json())->toHaveCount(2);

    // Keeping only term 1 removes term 2; a term with grading periods cannot go.
    $kept = $this->putJson("/api/v1/academic-years/{$year}/terms", [['id' => $terms[0]['id'], 'name' => ['ar' => 'أ'], 'ordinal' => 1, 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30']], $owner)
        ->assertOk()->json();
    expect(array_column($kept, 'id'))->toBe([$terms[0]['id']]);
    $this->putJson("/api/v1/academic-years/{$year}/terms", [['name' => ['ar' => 'ب'], 'ordinal' => 2, 'startsOn' => '2027-02-01', 'endsOn' => '2027-06-30']], $owner)
        ->assertStatus(409)->assertJsonPath('code', 'term-in-use');
    expect($this->getJson("/api/v1/academic-years/{$year}/terms", $owner)->json())->toHaveCount(1);
});

it('starts a rollover through the people module and refuses unknown rules', function (): void {
    [$owner, $branch] = yearsOwner('years-gamma', '+201000003003');
    $year = $this->postJson('/api/v1/academic-years', ['branchId' => $branch, 'name' => ['ar' => 'س'], 'startsOn' => '2026-09-01', 'endsOn' => '2027-06-30'], $owner)->json('id');
    $body = ['targetAcademicYearId' => $year, 'dryRun' => true];
    // Without a runner (the people module unbound) the endpoint says so.
    app()->offsetUnset(RolloverRunner::class);
    $this->postJson("/api/v1/academic-years/{$year}/rollover", $body, $owner)->assertStatus(422)->assertJsonPath('code', 'rollover-unavailable');

    app()->instance(RolloverRunner::class, new class implements RolloverRunner
    {
        public ?RolloverCommand $command = null;

        public function start(string $fromYearId, RolloverCommand $command): string
        {
            $this->command = $command;

            return resolve(JobService::class)->start('rollover', new ExampleWork)->id;
        }
    });
    $this->postJson("/api/v1/academic-years/{$year}/rollover", [...$body, 'promotionRule' => 'SOME'], $owner)->assertStatus(422)->assertJsonPath('code', 'invalid-rule');
    $res = $this->postJson("/api/v1/academic-years/{$year}/rollover", [...$body, 'exceptions' => [['studentId' => $year, 'action' => 'REPEAT']]], $owner)->assertStatus(202);
    expect($res->headers->get('Location'))->toBe('/api/v1/jobs/'.$res->json('id'))
        ->and($res->json('kind'))->toBe('rollover')
        ->and(resolve(RolloverRunner::class)->command->promotionRule)->toBe('ALL')
        ->and(resolve(RolloverRunner::class)->command->exceptions[0]->action)->toBe('REPEAT');
    $this->postJson("/api/v1/academic-years/{$year}/rollover", ['dryRun' => true], $owner)->assertStatus(400);
});

it('starts the academic year of a new institution in the current year on the very first day of it', function (): void {
    // Half past midnight in Cairo on 1 August is still July in UTC.
    $this->travelTo(CarbonImmutable::parse('2026-08-01 00:30', 'Africa/Cairo'));
    [$owner, $branch] = yearsOwner('years-first-day', '+201000003009');
    /** @var array{academic: array<string, mixed>} $template */
    $template = json_decode((string) file_get_contents(resource_path('backoffice/templates/tutoring-center.json')), true, flags: JSON_THROW_ON_ERROR);
    $tenant = (string) DB::table('tenancy_tenant')->where('code', 'years-first-day')->value('id');
    GradingClass::asSystem($tenant, static fn () => resolve(AcademicSeeder::class)->seed($template['academic'], $branch));

    $this->getJson('/api/v1/academic-years', $owner)->assertOk()->assertJsonPath('0.startsOn', '2026-08-01');
});
