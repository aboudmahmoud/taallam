<?php

declare(strict_types=1);

use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobStatus;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Jobs\ExampleWork;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

const JB_A = '0190a4c2-0000-7000-8000-0000000006a1';
const JB_B = '0190a4c2-0000-7000-8000-0000000006b1';
const JB_OWNER = '0190a4c2-0000-7000-8000-0000000006c1';
const JB_OTHER = '0190a4c2-0000-7000-8000-0000000006c2';

/** @return array<string, string> */
function jbAs(string $user, string $tenant = JB_A, string $permissions = ''): array
{
    return ['X-Test-User' => $user, 'X-Test-Tenant' => $tenant, 'X-Test-Permissions' => $permissions];
}

function startJob(string $outcome = 'ok'): string
{
    test()->actingInTenant(JB_A, JB_OWNER);
    $id = resolve(JobService::class)->start('rollover', new ExampleWork($outcome))->id;
    test()->setContext(null);

    return $id;
}

function workOnce(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1])->assertExitCode(0);
}

beforeEach(function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
    config(['queue.default' => 'database']);
    ExampleWork::$contexts = [];
});

it('shows a queued job, then its result after the work ran in the starter\'s tenant and identity', function (): void {
    $id = startJob();

    $queued = $this->assertMatchesOpenApi($this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OWNER)))->assertOk();
    expect($queued->json())->toBe([
        'id' => $id, 'kind' => 'rollover', 'status' => 'QUEUED', 'progress' => 0,
        'resultFileId' => null, 'error' => null, 'result' => null,
    ]);

    workOnce();

    $done = $this->assertMatchesOpenApi($this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OWNER)))->assertOk();
    expect($done->json('status'))->toBe('SUCCEEDED')
        ->and($done->json('progress'))->toBe(100)
        ->and($done->json('resultFileId'))->toBe('0190a4c2-0000-7000-8000-00000000f11e')
        ->and($done->json('result'))->toEqual(['imported' => 3, 'report' => ['rows' => []]]) // MySQL JSON reorders keys
        ->and(ExampleWork::$contexts)->toBe([['tenant' => JB_A, 'user' => JB_OWNER]])
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('reports a domain failure with its code and hides other failures', function (): void {
    $domain = startJob('domain');
    $crash = startJob('crash');
    workOnce();
    workOnce();

    $failed = $this->getJson("/api/v1/jobs/{$domain}", jbAs(JB_OWNER))->assertJsonPath('status', 'FAILED');
    $response = $this->getJson("/api/v1/jobs/{$crash}", jbAs(JB_OWNER));

    expect($failed->json('error'))->toEqual(['status' => 422, 'code' => 'rollover-blocked', 'detail' => 'Close the year first'])
        ->and($response->json('error'))->toEqual(['status' => 422, 'code' => 'job-failed', 'detail' => 'The job failed'])
        ->and($response->getContent())->not->toContain('password');
});

it('reports a job whose worker went silent for 10 minutes as interrupted', function (): void {
    $id = startJob();
    DB::table('platform_job')->update(['status' => 'RUNNING', 'updated_at' => now()->utc()->subMinutes(11)->format('Y-m-d H:i:s.u')]);

    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OWNER))
        ->assertJsonPath('status', 'FAILED')
        ->assertJsonPath('error', ['status' => 500, 'code' => 'interrupted', 'detail' => 'The job was interrupted']);

    DB::table('platform_job')->update(['updated_at' => now()->utc()->subMinutes(9)->format('Y-m-d H:i:s.u')]);
    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OWNER))->assertJsonPath('status', 'RUNNING');
});

it('clamps reported progress below 100 until the job succeeds', function (): void {
    $id = startJob();
    $this->actingInTenant(JB_A, JB_OWNER);
    $jobs = resolve(JobService::class);

    $jobs->progressFor($id)->update(150);
    expect($jobs->get($id)->progress)->toBe(99);
    $jobs->progressFor($id)->update(-5);
    expect($jobs->get($id)->progress)->toBe(0)
        ->and($jobs->get($id)->status)->toBe(JobStatus::Queued);
});

it('shows a job only to its starter and to holders of common:job:view-any, within the tenant', function (): void {
    $id = startJob();

    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OTHER))->assertStatus(404)->assertJsonPath('code', 'not-found');
    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OTHER, JB_A, 'common:job:view-any'))->assertOk();
    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OTHER, JB_A, 'common:*'))->assertOk();
    $this->getJson("/api/v1/jobs/{$id}", jbAs(JB_OWNER, JB_B, '*'))->assertStatus(404);
    $this->getJson("/api/v1/jobs/{$id}")->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    $this->getJson('/api/v1/jobs/not-a-uuid', jbAs(JB_OWNER))->assertStatus(400)->assertJsonPath('type', 'about:blank');
    $this->getJson('/api/v1/jobs/0190a4c2-0000-7000-8000-000000000000', jbAs(JB_OWNER))->assertStatus(404);
});
