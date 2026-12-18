<?php

declare(strict_types=1);

use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Pagination\Keyset;
use App\Platform\Http\Pagination\PageRequest;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

/*
| A sample list endpoint built on the pagination helper, checked against the frozen contract
| (searchAuditEvents). The real endpoint arrives with the audit module (P03-T09).
*/
it('produces list pages that match the contract', function (): void {
    $tenant = '0190a4c2-0000-7000-8000-0000000000f1';
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
    $this->actingInTenant($tenant);
    $audit = resolve(AuditTrail::class);
    foreach (range(1, 3) as $i) {
        $audit->record('sample.action', 'Widget', '0190a4c2-0000-7000-8000-00000000010'.$i, null, ['n' => $i]);
    }
    $this->setContext(null);

    Route::middleware('api')->get('/api/v1/audit-events', fn (Request $request): CursorPage => Keyset::paginate(
        TenantDB::table('audit_audit_event'),
        ['at' => 'desc', 'id' => 'desc'],
        PageRequest::fromRequest($request),
    )->map(fn (object $row): array => array_filter([
        'id' => $row->id,
        'at' => str_replace(' ', 'T', $row->at).'Z',
        'action' => $row->action,
        'entityType' => $row->entity_type,
        'entityId' => $row->entity_id,
        'after' => is_string($row->after) ? json_decode($row->after, true) : null,
    ], fn (mixed $v): bool => $v !== null)));

    $headers = ['X-Test-User' => '0190a4c2-0000-7000-8000-0000000000f2', 'X-Test-Tenant' => $tenant];
    $first = $this->assertMatchesOpenApi($this->getJson('/api/v1/audit-events?limit=2', $headers))->assertOk();
    expect($first->json('items'))->toHaveCount(2)->and($first->json('nextCursor'))->toBeString();

    $last = $this->assertMatchesOpenApi($this->getJson('/api/v1/audit-events?limit=2&cursor='.$first->json('nextCursor'), $headers))->assertOk();
    expect($last->json('items'))->toHaveCount(1)->and($last->json('nextCursor'))->toBeNull();
});
