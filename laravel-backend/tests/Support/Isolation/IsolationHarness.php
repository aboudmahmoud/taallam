<?php

declare(strict_types=1);

namespace Tests\Support\Isolation;

use App\Platform\Tenancy\BelongsToTenant;
use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantScope;
use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\PendingTenantTables;
use Tests\Support\TenantModels;
use Throwable;

/**
 * The cross-tenant matrix of 03 §5.1 L7, run against one model (P01-T15). It makes a row in
 * tenant A and one in tenant B through the model's factory, then, from tenant A, tries to
 * list, find, update, delete, save and re-tenant B's row, and from no context at all tries
 * to read and write. Every leak or missing refusal is returned as one line; an isolated
 * model returns []. Callers run it inside a rolled-back transaction (RefreshDatabase).
 */
final class IsolationHarness
{
    public const string TENANT_A = '0190a4c2-0000-7000-8000-00000000150a';

    public const string TENANT_B = '0190a4c2-0000-7000-8000-00000000150b';

    /**
     * Tables with a tenant_id column that, on purpose, have no tenant-scoped model: platform
     * plumbing whose code filters or stamps the tenant itself and is covered by its own tests.
     */
    public const array TABLES_WITHOUT_TENANT_SCOPE = [
        'platform_outbox_event' => 'written in the tenant (OutboxWriter), read by the relay across tenants',
        'platform_delayed_event' => 'DelayedEvents checks the tenant; the relay releases across tenants',
    ];

    /** @var list<string> */
    private array $problems = [];

    private function __construct(private readonly string $class) {}

    /**
     * @param  class-string<Model>  $class
     * @return list<string>
     */
    public static function probe(string $class): array
    {
        $harness = new self($class);
        $context = resolve(TenantContext::class);
        $previous = $context->current();

        try {
            $harness->run();
        } finally {
            $context->set($previous);
        }

        return $harness->problems;
    }

    /**
     * Models and tables the matrix would miss: a model on a tenant table without the trait, a
     * tenant table with no model nor a reviewed exemption, a tenant model the harness cannot
     * make rows for.
     *
     * @param  list<class-string<Model>>  $models
     * @return list<string>
     */
    public static function coverageProblems(array $models): array
    {
        $problems = [];
        $scopedTables = [...TenantModels::TABLES_WITHOUT_MODEL, ...array_keys(PendingTenantTables::TABLES)];

        foreach ($models as $class) {
            $table = (new $class)->getTable();
            $scoped = in_array(BelongsToTenant::class, class_uses_recursive($class), true);
            if (! $scoped && Schema::hasColumn($table, TenantScope::COLUMN)) {
                $problems[] = "{$class} reads {$table}, which has tenant_id, without BelongsToTenant";
            }
            if ($scoped) {
                $scopedTables[] = $table;
                if (! method_exists($class, 'factory')) {
                    $problems[] = "{$class} has no factory; the isolation harness cannot make its rows";
                }
                if (array_key_exists($table, PendingTenantTables::TABLES)) {
                    $problems[] = "{$table} has a model now: remove it from PendingTenantTables";
                }
            }
        }

        foreach (self::tenantColumnTables() as $table) {
            if (! in_array($table, $scopedTables, true) && ! array_key_exists($table, self::TABLES_WITHOUT_TENANT_SCOPE)) {
                $problems[] = "table {$table} has tenant_id but no tenant model, nor an entry in TABLES_WITHOUT_MODEL, PendingTenantTables or TABLES_WITHOUT_TENANT_SCOPE";
            }
        }

        return $problems;
    }

    /** @return list<string> */
    public static function tenantColumnTables(): array
    {
        /** @var list<string> */
        return array_map(
            static fn (object $row): string => (string) ($row->name ?? ''),
            DB::select(
                'select table_name as name from information_schema.columns where table_schema = database() and column_name = ? order by table_name',
                [TenantScope::COLUMN],
            ),
        );
    }

    private function run(): void
    {
        $class = $this->class;
        if (! method_exists($class, 'factory')) {
            $this->problems[] = 'no factory';

            return;
        }
        self::ensureTenants();
        new $class; // boots the model and its global scopes
        if (! $class::hasGlobalScope(TenantScope::class)) {
            $this->problems[] = 'TenantScope is not registered';
        }

        $mine = $this->in(self::TENANT_A, fn (): Model => $this->make(self::TENANT_A));
        $theirs = $this->in(self::TENANT_B, fn (): Model => $this->make(self::TENANT_B));
        if (! $mine instanceof Model || ! $theirs instanceof Model) {
            $this->problems[] = 'could not create rows in tenant A and B';

            return;
        }
        $theirKey = $theirs->getKey();
        $column = $this->updatableColumn();
        $snapshot = fn (): ?array => $this->in(self::TENANT_B, fn (): ?array => $class::query()->find($theirKey)?->getAttributes());
        $before = $snapshot();

        $this->in(self::TENANT_A, function () use ($class, $theirs, $theirKey, $column): void {
            $this->check('list shows only tenant A', fn (): bool => $class::query()->get()->every(
                fn (Model $m): bool => $m->getAttribute(TenantScope::COLUMN) === self::TENANT_A,
            ) && $class::query()->count() >= 1);
            $this->check('find of a tenant B id returns null', fn (): bool => $class::query()->find($theirKey) === null);
            $this->check('exists() on a tenant B id is false', fn (): bool => ! $class::query()->whereKey($theirKey)->exists());
            $this->check('query update of a tenant B row touches nothing', fn (): bool => $class::query()->whereKey($theirKey)->update([$column => $this->freshValue($column)]) === 0);
            $this->check('query delete of a tenant B row touches nothing', fn (): bool => $class::query()->whereKey($theirKey)->delete() === 0);

            $this->refuses('saving a loaded tenant B row', CrossTenantWrite::class, function () use ($theirs, $column): void {
                $theirs->setAttribute($column, $this->freshValue($column));
                $theirs->save();
            });
            $this->refuses('deleting a loaded tenant B row', CrossTenantWrite::class, fn (): ?bool => $theirs->delete());
            $this->refuses('creating a row for tenant B', CrossTenantWrite::class, fn (): Model => $this->make(self::TENANT_B));
        });

        $context = resolve(TenantContext::class);
        $context->clear();
        $this->refuses('reading without a context', TenantContextMissing::class, fn (): bool => $class::query()->exists());
        $this->refuses('creating without a context', TenantContextMissing::class, fn (): Model => $this->make(null));

        $after = $snapshot();
        $this->check('the tenant B row is untouched', fn (): bool => $before !== null && $after === $before);
    }

    /** Tenant rows for A and B: tenant tables reference tenancy_tenant. */
    public static function ensureTenants(): void
    {
        $now = now()->utc()->format('Y-m-d H:i:s.u');
        foreach ([self::TENANT_A => 'isolation-a', self::TENANT_B => 'isolation-b'] as $id => $code) {
            DB::table('tenancy_tenant')->insertOrIgnore([
                'id' => $id, 'code' => $code, 'name' => '{"ar":"عزل"}', 'institution_type' => 'SCHOOL', 'deployment' => 'SHARED',
                'settings' => '{}', 'status' => 'ACTIVE', 'version' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** A row of `$tenant` (tenant_id given, as code that copies it from a request would). */
    private function make(?string $tenant): Model
    {
        /** @var Factory<Model> $factory */
        $factory = ($this->class)::factory();
        $model = $factory->make($tenant === null ? [] : [TenantScope::COLUMN => $tenant]);
        $model->save();

        return $model;
    }

    /**
     * A column the factory fills, to write a harmless value with. Read in tenant A: raw() makes
     * the rows a factory refers to (the user of a session …).
     */
    private function updatableColumn(): string
    {
        /** @var Factory<Model> $factory */
        $factory = ($this->class)::factory();
        $raw = $this->in(self::TENANT_A, fn (): array => $factory->raw()) ?? [];

        return (string) (array_key_first($raw) ?? TenantScope::COLUMN);
    }

    private function freshValue(string $column): mixed
    {
        /** @var Factory<Model> $factory */
        $factory = ($this->class)::factory();

        return $factory->raw()[$column] ?? null;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T|null
     */
    private function in(string $tenant, Closure $callback): mixed
    {
        try {
            return resolve(TenantContext::class)->runWith(new RequestContext(tenantId: $tenant), $callback);
        } catch (Throwable $e) {
            $this->problems[] = 'unexpected '.$e::class.": {$e->getMessage()}";

            return null;
        }
    }

    /** @param Closure(): bool $holds */
    private function check(string $what, Closure $holds): void
    {
        try {
            if (! $holds()) {
                $this->problems[] = "leak: {$what} does not hold";
            }
        } catch (Throwable $e) {
            $this->problems[] = "{$what}: unexpected ".$e::class.": {$e->getMessage()}";
        }
    }

    /**
     * @param  class-string<Throwable>  $expected
     * @param  Closure(): mixed  $attempt
     */
    private function refuses(string $what, string $expected, Closure $attempt): void
    {
        $savepoint = DB::transactionLevel() > 0;
        if ($savepoint) {
            DB::beginTransaction();
        }

        try {
            $attempt();
            $this->problems[] = "leak: {$what} was allowed";
        } catch (Throwable $e) {
            if (! $e instanceof $expected) {
                $this->problems[] = "{$what}: expected {$expected}, got ".$e::class.": {$e->getMessage()}";
            }
        } finally {
            if ($savepoint) {
                DB::rollBack();
            }
        }
    }
}
