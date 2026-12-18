<?php

declare(strict_types=1);

use App\Platform\Http\Pagination\Cursor;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Pagination\Keyset;
use App\Platform\Http\Pagination\PageRequest;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Models\Widget;
use Tests\Support\Fakes\HeaderAuthenticator;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
});

const CP_A = '0190a4c2-0000-7000-8000-0000000000c1';
const CP_B = '0190a4c2-0000-7000-8000-0000000000c2';

/** 7 widgets in A with versions 1,1,2,2,3,3,3 and 2 in B. */
function seedWidgets(): void
{
    test()->actingInTenant(CP_B);
    Widget::query()->create(['name' => 'b1', 'version' => 1]);
    Widget::query()->create(['name' => 'b2', 'version' => 9]);
    test()->actingInTenant(CP_A);
    foreach ([1, 1, 2, 2, 3, 3, 3] as $i => $version) {
        Widget::query()->create(['name' => "a{$i}", 'version' => $version]);
    }
}

/** @return list<string> every name, walking the list page by page */
function walk(array $order, int $limit): array
{
    $names = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = Keyset::paginate(Widget::query(), $order, new PageRequest($cursor, $limit));
        foreach ($page->items as $widget) {
            $names[] = $widget->name;
        }
        $cursor = $page->nextCursor;
        expect(++$pages)->toBeLessThan(20);
    } while ($cursor !== null);

    return $names;
}

it('walks a list in pages with a mixed-direction keyset and no gaps or repeats', function (): void {
    seedWidgets();
    $order = ['version' => 'desc', 'id' => 'asc'];
    $expected = Widget::query()->orderByDesc('version')->orderBy('id')->pluck('name')->all();

    expect(walk($order, 2))->toBe($expected)
        ->and(walk($order, 3))->toBe($expected)
        ->and(walk($order, 7))->toBe($expected)
        ->and(walk(['name' => 'asc', 'id' => 'asc'], 4))->toBe(['a0', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6']);
});

it('returns nextCursor null on the last page, also when the page is exactly full', function (): void {
    seedWidgets();

    $page = Keyset::paginate(Widget::query(), ['id' => 'asc'], new PageRequest(null, 7));

    expect($page->items)->toHaveCount(7)->and($page->nextCursor)->toBeNull();
});

it('serialises as items and nextCursor only', function (): void {
    seedWidgets();
    Route::middleware('api')->get('/api/v1/_test/widgets', fn (Request $request): CursorPage => Keyset::paginate(
        Widget::query()->select(['id', 'name', 'version']),
        ['name' => 'asc', 'id' => 'asc'],
        PageRequest::fromRequest($request),
    )->map(fn (object $w): array => ['name' => $w->name]));

    $first = $this->getJson('/api/v1/_test/widgets?limit=5', ['X-Test-User' => 'u', 'X-Test-Tenant' => CP_A]);
    $first->assertOk();
    expect(array_keys($first->json()))->toBe(['items', 'nextCursor'])
        ->and($first->json('items'))->toHaveCount(5)
        ->and($first->json('nextCursor'))->toBeString()->not->toContain('=');
});

it('clamps limit into 1..200 with default 50, and rejects a non-integer limit with 400', function (): void {
    $make = fn (array $query): PageRequest => PageRequest::fromRequest(Request::create('/x', 'GET', $query));

    expect($make([])->limit)->toBe(50)
        ->and($make(['limit' => '0'])->limit)->toBe(1)
        ->and($make(['limit' => '-5'])->limit)->toBe(1)
        ->and($make(['limit' => '500'])->limit)->toBe(200)
        ->and($make(['limit' => '120'])->limit)->toBe(120)
        ->and($make(['cursor' => ''])->cursor)->toBeNull();

    Route::middleware('api')->get('/api/v1/_test/limit', fn (Request $request): array => ['limit' => PageRequest::fromRequest($request)->limit]);
    $this->getJson('/api/v1/_test/limit?limit=abc')
        ->assertStatus(400)
        ->assertJsonPath('type', 'about:blank')
        ->assertJsonPath('detail', "Failed to convert 'limit' with value: 'abc'");
});

it('rejects cursors that do not belong to the list with 422 invalid-cursor', function (string $cursor): void {
    Route::middleware('api')->get('/api/v1/_test/widgets', fn (Request $request): CursorPage => Keyset::paginate(
        Widget::query(),
        ['version' => 'desc', 'id' => 'asc'],
        PageRequest::fromRequest($request),
    ));

    $this->getJson('/api/v1/_test/widgets?cursor='.urlencode($cursor), ['X-Test-User' => 'u', 'X-Test-Tenant' => CP_A])
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid-cursor');
})->with([
    'not base64' => ['%%%'],
    'kotlin notification cursor' => [rtrim(strtr(base64_encode('1700000000000:0:0190a4c2-0000-7000-8000-000000000001'), '+/', '-_'), '=')],
    'raw uuid' => ['0190a4c2-0000-7000-8000-000000000001'],
    'wrong key count' => [Cursor::encode([3])],
    'nested value' => [rtrim(strtr(base64_encode('{"k":[[1],"x"]}'), '+/', '-_'), '=')],
]);

it('round-trips cursor values', function (): void {
    $values = ['2026-03-01 08:00:00.123456', 42, 'عربي/ok', true];

    expect(Cursor::decode(Cursor::encode($values), 4))->toBe($values)
        ->and(fn (): array => Cursor::decode(Cursor::encode($values), 3))->toThrow(DomainProblem::class);
});

it('never shows rows of another tenant across pages', function (): void {
    seedWidgets();

    expect(walk(['id' => 'asc'], 2))->toHaveCount(7)->each->toStartWith('a');
});
