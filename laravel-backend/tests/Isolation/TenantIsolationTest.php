<?php

declare(strict_types=1);

namespace Tests\Isolation;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Isolation\IsolationHarness;
use Tests\Support\RefreshDatabase;
use Tests\Support\TenantModels;

/*
| Generated cross-tenant matrix (03 §5.1 L7, P01-T15): one dataset row per model that uses
| BelongsToTenant, found by the model registry. A new tenant model is covered by adding it;
| a model or table outside the matrix fails the coverage test. Cannot be skipped.
*/

uses(RefreshDatabase::class);

it('isolates every tenant model across tenants', function (string $model): void {
    expect(IsolationHarness::probe($model))->toBe([]);
})->with(fn (): array => TenantModels::tenantOwned());

it('covers every table that has a tenant_id column', function (): void {
    expect(IsolationHarness::coverageProblems(TenantModels::all()))->toBe([]);
});

it('fails for a model that forgot BelongsToTenant', function (): void {
    expect(IsolationHarness::coverageProblems([...TenantModels::all(), UnscopedWidget::class]))
        ->toBe([UnscopedWidget::class.' reads test_widget, which has tenant_id, without BelongsToTenant']);

    $problems = IsolationHarness::probe(UnscopedWidget::class);
    expect($problems)->toContain(
        'TenantScope is not registered',
        'leak: list shows only tenant A does not hold',
        'leak: find of a tenant B id returns null does not hold',
        'leak: query delete of a tenant B row touches nothing does not hold',
        'leak: saving a loaded tenant B row was allowed',
        'leak: reading without a context was allowed',
    );
});

it('fails for a tenant table nobody accounts for', function (): void {
    expect(IsolationHarness::coverageProblems([]))->toContain(
        'table test_widget has tenant_id but no tenant model, nor an entry in TABLES_WITHOUT_MODEL, PendingTenantTables or TABLES_WITHOUT_TENANT_SCOPE',
    );
});

/** The mistake the harness exists to catch: a model on a tenant table without the trait. */
#[Unguarded]
#[Table(name: 'test_widget')]
#[UseFactory(UnscopedWidgetFactory::class)]
final class UnscopedWidget extends Model
{
    /** @use HasFactory<UnscopedWidgetFactory> */
    use HasFactory;

    use HasUuids;
}

/** @extends Factory<UnscopedWidget> */
final class UnscopedWidgetFactory extends Factory
{
    protected $model = UnscopedWidget::class;

    public function definition(): array
    {
        return ['name' => 'unscoped-'.mt_rand()];
    }
}
