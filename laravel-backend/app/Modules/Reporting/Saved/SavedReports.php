<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Saved;

use App\Modules\Identity\IdentityApi;
use App\Modules\Reporting\Engine\ReportEngine;
use App\Modules\Reporting\Engine\ReportSpec;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;
use stdClass;

/**
 * Saved reports (Kotlin `SavedReports`). Their owner changes them; people whose active role is in `sharedWithRoles` run
 * them. Sharing hands over the layout only: rows are always read with the permissions and scope of whoever runs it.
 *
 * @phpstan-type Row array{id: string, owner: string, name: array{ar: string, en: string|null}, spec: ReportSpec, roles: list<string>, version: int}
 */
final readonly class SavedReports
{
    private const string ROLE_KEY = '/^[a-z0-9-]{1,60}$/';

    public function __construct(private ReportEngine $engine, private IdentityApi $identity, private AuditTrail $audit, private TenantContext $context) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return TenantDB::transaction(function (): array {
            $role = $this->role();
            $rows = array_values(array_filter($this->rows(), fn (array $r): bool => $this->visible($r, $role) && $this->engine->canRead($r['spec']->source)));
            $names = [];
            foreach (array_unique(array_column($rows, 'owner')) as $o) {
                $names[$o] = $this->identity->displayName($o);
            }

            return array_map(fn (array $r): array => $this->dto($r, $names[$r['owner']] ?? null), $rows);
        });
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $r = $this->load($id);

        return $this->dto($r, $this->identity->displayName($r['owner']));
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        [$name, $spec, $roles] = $this->check($b);
        $ctx = $this->context->require();
        $id = (string) Str::uuid7();
        $now = Instant::toDb(Instant::now());
        TenantDB::transaction(function () use ($ctx, $id, $now, $name, $spec, $roles): void {
            TenantDB::insert('reporting_report', [
                'id' => $id, 'owner_id' => $ctx->requireUser(), 'name' => json_encode(Binding::store($name), JSON_UNESCAPED_UNICODE), 'source' => $spec->source,
                'definition' => json_encode($spec->json(), JSON_UNESCAPED_UNICODE), 'shared_with_roles' => json_encode($roles), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record('common.report.create', 'Report', $id, after: ['source' => $spec->source, 'sharedWithRoles' => $roles]);
        });

        return $this->get($id);
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    public function update(string $id, array $b, ?int $expected): array
    {
        TenantDB::transaction(function () use ($id, $b, $expected): void {
            $r = $this->own($id);
            [$name, $spec, $roles] = $this->check($b);
            Versioning::update(TenantDB::table('reporting_report')->where('id', $id)->whereNull('deleted_at'), $expected ?? $r['version'], [
                'name' => json_encode(Binding::store($name), JSON_UNESCAPED_UNICODE), 'source' => $spec->source, 'definition' => json_encode($spec->json(), JSON_UNESCAPED_UNICODE),
                'shared_with_roles' => json_encode($roles), 'updated_at' => Instant::toDb(Instant::now()),
            ]);
            $this->audit->record('common.report.update', 'Report', $id, after: ['source' => $spec->source, 'sharedWithRoles' => $roles]);
        });

        return $this->get($id);
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $this->own($id);
            TenantDB::table('reporting_report')->where('id', $id)->update(['deleted_at' => Instant::toDb(Instant::now()), 'version' => new Expression('version + 1')]);
            $this->audit->record('common.report.delete', 'Report', $id);
        });
    }

    /**
     * The report with filters given for this run only: they replace the saved filters on the same fields, and null
     * removes them.
     *
     * @param  array<array-key, mixed>  $overrides
     * @return array{0: array{ar: string, en: string|null}, 1: ReportSpec}
     */
    public function forRun(string $id, array $overrides): array
    {
        $r = $this->load($id);
        $fields = array_map(strval(...), array_keys($overrides));
        $s = $r['spec'];
        $filters = [...array_values(array_filter($s->filters, static fn (array $f): bool => ! in_array($f['field'], $fields, true))), ...ReportSpec::filters($overrides)];

        return [$r['name'], new ReportSpec($s->source, $s->columns, $filters, $s->groupBy, $s->sort)];
    }

    /**
     * @param  array<string, mixed>  $b
     * @return array{0: array{ar: string, en: string|null}, 1: ReportSpec, 2: list<string>}
     */
    private function check(array $b): array
    {
        $spec = ReportSpec::fromBody($b);
        $name = $b['name'] ?? null;
        $ar = is_array($name) ? ($name['ar'] ?? null) : null;
        $en = is_array($name) ? ($name['en'] ?? null) : null;
        if (! is_string($ar) || trim($ar) === '' || mb_strlen($ar) > 120 || ($en !== null && (! is_string($en) || mb_strlen($en) > 120))) {
            throw new DomainProblem('invalid-report', 'Give the report a name of up to 120 characters', ['field' => 'name']);
        }
        $roles = $b['sharedWithRoles'] ?? [];
        if (! is_array($roles) || count($roles) > 20 || array_filter($roles, static fn (mixed $r): bool => ! is_string($r) || preg_match(self::ROLE_KEY, $r) !== 1) !== []) {
            throw new DomainProblem('invalid-report', 'Roles are given by their keys', ['field' => 'sharedWithRoles']);
        }
        $this->engine->validate($spec);

        /** @var list<string> $roles */
        return [['ar' => $ar, 'en' => $en], $spec, array_values(array_unique($roles))];
    }

    /** @return Row */
    private function load(string $id): array
    {
        $r = $this->rows($id)[0] ?? null;
        if ($r === null || ! $this->visible($r, $this->role())) {
            throw new NotFoundProblem('Report', $id);
        }

        return $r;
    }

    /** @return Row */
    private function own(string $id): array
    {
        $r = $this->load($id);
        if ($r['owner'] !== $this->context->require()->userId) {
            throw new DomainProblem('report-read-only', 'Only its owner can change this report; save a copy instead');
        }

        return $r;
    }

    private function role(): ?string
    {
        $a = $this->context->require()->assignmentId;

        return $a === null ? null : $this->identity->roleKeyOf($a);
    }

    /** @param  Row  $r */
    private function visible(array $r, ?string $role): bool
    {
        return $r['owner'] === $this->context->require()->userId || ($role !== null && in_array($role, $r['roles'], true));
    }

    /** @return list<Row> */
    private function rows(?string $id = null): array
    {
        $q = TenantDB::table('reporting_report')->whereNull('deleted_at')->oldest()->orderBy('id');
        if ($id !== null) {
            $q->where('id', $id);
        }

        return array_values(array_map(static function (stdClass $r): array {
            /** @var array<string, mixed> $definition */
            $definition = json_decode((string) $r->definition, true);
            /** @var array<string, mixed> $name */
            $name = json_decode((string) $r->name, true);
            /** @var list<string> $roles */
            $roles = json_decode((string) $r->shared_with_roles, true);

            return ['id' => (string) $r->id, 'owner' => (string) $r->owner_id, 'name' => Binding::show($name) ?? ['ar' => '', 'en' => null], 'spec' => ReportSpec::fromJson($definition),
                'roles' => $roles, 'version' => (int) $r->version];
        }, $q->get()->all()));
    }

    /**
     * @param  Row  $r
     * @return array<string, mixed> contract schema ReportDefinition
     */
    private function dto(array $r, ?string $ownerName): array
    {
        return ['id' => $r['id'], 'name' => $r['name'], ...$r['spec']->json(), 'sharedWithRoles' => $r['roles'], 'mine' => $r['owner'] === $this->context->require()->userId,
            'ownerName' => $ownerName, 'version' => $r['version']];
    }
}
