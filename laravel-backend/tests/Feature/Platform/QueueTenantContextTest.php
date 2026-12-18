<?php

declare(strict_types=1);

use App\Platform\Queue\MissingJobContext;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\Jobs\RecordTenant;
use Tests\Fixtures\Jobs\SweepAllTenants;
use Tests\Fixtures\Jobs\UndeclaredJob;

uses(RefreshDatabase::class);

const QT_A = '0190a4c2-0000-7000-8000-0000000000a4';
const QT_B = '0190a4c2-0000-7000-8000-0000000000b4';

beforeEach(function (): void {
    RecordTenant::$seen = [];
    SweepAllTenants::$hadContext = null;
    config(['queue.default' => 'database']);
});

function work(int $jobs = 1): void
{
    for ($i = 0; $i < $jobs; $i++) {
        test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1])->assertExitCode(0);
    }
}

it('runs a job dispatched in tenant A in tenant A, and leaves no context behind', function (): void {
    $this->setContext(new RequestContext(QT_A, 'user-a'));
    dispatch(new RecordTenant('first'));
    $this->setContext(new RequestContext(QT_B, 'user-b'));
    dispatch(new RecordTenant('second'));
    $this->setContext(null);

    work(2);

    expect(RecordTenant::$seen)->toBe([
        ['tenant' => QT_A, 'user' => 'user-a', 'label' => 'first'],
        ['tenant' => QT_B, 'user' => 'user-b', 'label' => 'second'],
    ])->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('clears the context after a failing job', function (): void {
    $this->setContext(new RequestContext(QT_A));
    dispatch(new RecordTenant('boom', fail: true));
    $this->setContext(null);

    work();

    expect(RecordTenant::$seen[0]['tenant'])->toBe(QT_A)
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('restores the dispatching context after a sync job', function (): void {
    config(['queue.default' => 'sync']);
    $this->setContext(new RequestContext(QT_B, 'user-b'));

    dispatch(new RecordTenant('sync'));

    expect(RecordTenant::$seen[0]['tenant'])->toBe(QT_B)
        ->and(resolve(TenantContext::class)->tenantId())->toBe(QT_B);
});

it('refuses a tenant-aware job dispatched without a tenant', function (): void {
    expect(fn (): PendingDispatch => dispatch(new RecordTenant('none')))->toThrow(MissingJobContext::class, 'without a tenant');
});

it('refuses a job that declares neither TenantAware nor SystemJob', function (): void {
    $this->setContext(new RequestContext(QT_A));

    expect(fn (): PendingDispatch => dispatch(new UndeclaredJob))->toThrow(MissingJobContext::class, 'must use TenantAware');
});

it('runs a system job without any context, even when dispatched from a tenant', function (): void {
    $this->setContext(new RequestContext(QT_A));
    dispatch(new SweepAllTenants);
    $this->setContext(null);

    work();

    expect(SweepAllTenants::$hadContext)->toBeFalse();
});
