<?php

declare(strict_types=1);

use App\Platform\Http\Problems\InvalidRequestProblem;
use App\Platform\Http\Problems\StaleVersionProblem;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Models\VersionedWidget;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

const VW_TENANT = '0190a4c2-0000-7000-8000-0000000002a1';

/** @return array<string, string> */
function vwHeaders(?string $ifMatch = null): array
{
    return array_filter(['X-Test-User' => 'u', 'X-Test-Tenant' => VW_TENANT, 'If-Match' => $ifMatch], fn (?string $v): bool => $v !== null);
}

beforeEach(function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
});

it('parses the If-Match forms Kotlin accepts', function (?string $header, ?int $expected): void {
    expect(Versioning::parse($header))->toBe($expected);
})->with([
    'quoted' => ['"3"', 3],
    'weak' => ['W/"3"', 3],
    'bare' => ['3', 3],
    'padded' => ['  "12"  ', 12],
    'absent' => [null, null],
    'blank' => ['  ', null],
    'any' => ['*', null],
]);

it('rejects malformed If-Match values with 400 invalid-request', function (string $header): void {
    expect(fn (): ?int => Versioning::parse($header))->toThrow(InvalidRequestProblem::class, 'If-Match must carry a version number');
})->with(['abc', 'W/abc', '"3.0"', '3a', '" 3"', 'W/ "3"', '99999999999999999999']);

it('increments the version on every update and refuses a stale copy', function (): void {
    $this->actingInTenant(VW_TENANT);
    $widget = VersionedWidget::query()->create(['name' => 'pen']);
    $copy = VersionedWidget::query()->findOrFail($widget->id);

    $widget->update(['name' => 'pencil']);
    expect($widget->version)->toBe(1)
        ->and(VersionedWidget::query()->findOrFail($widget->id)->version)->toBe(1);

    expect(fn () => $copy->update(['name' => 'marker']))->toThrow(StaleVersionProblem::class)
        ->and(VersionedWidget::query()->findOrFail($widget->id)->name)->toBe('pencil');

    $widget->save();
    expect($widget->version)->toBe(1); // nothing dirty: no write, no bump
});

it('compares If-Match with the stored version and answers with the new ETag', function (): void {
    $this->actingInTenant(VW_TENANT);
    $id = VersionedWidget::query()->create(['name' => 'pen'])->id;
    $this->setContext(null);

    Route::middleware(['api', 'if-match'])->put('/api/v1/_test/widgets/{id}', function (Request $request, string $id): JsonResponse {
        $widget = VersionedWidget::query()->findOrFail($id)->checkVersion(Versioning::expected($request));
        $widget->update(['name' => $request->string('name')->toString()]);

        return Versioning::withEtag(response()->json(['name' => $widget->name, 'version' => $widget->version]), $widget->version);
    });

    $this->putJson("/api/v1/_test/widgets/{$id}", ['name' => 'a'], vwHeaders('"0"'))->assertOk()->assertHeader('ETag', '"1"');
    $this->putJson("/api/v1/_test/widgets/{$id}", ['name' => 'b'], vwHeaders('W/"1"'))->assertOk()->assertHeader('ETag', '"2"');
    $this->putJson("/api/v1/_test/widgets/{$id}", ['name' => 'c'], vwHeaders('"1"'))
        ->assertStatus(412)
        ->assertJsonPath('code', 'stale-version');
    $this->putJson("/api/v1/_test/widgets/{$id}", ['name' => 'c'], vwHeaders('two'))
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid-request');
    $this->putJson("/api/v1/_test/widgets/{$id}", ['name' => 'd'], vwHeaders())->assertOk()->assertHeader('ETag', '"3"');
});

it('offers a compare-and-set update for query builder code', function (): void {
    $this->actingInTenant(VW_TENANT);
    $id = VersionedWidget::query()->create(['name' => 'pen'])->id;

    expect(Versioning::update(TenantDB::table('test_widget')->where('id', $id), 0, ['name' => 'a']))->toBe(1)
        ->and(fn (): int => Versioning::update(TenantDB::table('test_widget')->where('id', $id), 0, ['name' => 'b']))->toThrow(StaleVersionProblem::class)
        ->and(TenantDB::table('test_widget')->where('id', $id)->value('name'))->toBe('a')
        ->and(Versioning::etag(7))->toBe('"7"');
});
