<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Controllers;

use App\Modules\People\Models\StaffContract;
use App\Modules\People\Models\StaffQualification;
use App\Modules\People\Models\StaffTeachable;
use App\Modules\People\Staff\StaffService;
use App\Platform\Http\Binding;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Staff records and contracts (Kotlin `StaffController`).
 *
 * @phpstan-import-type StaffDetail from StaffService
 * @phpstan-import-type StaffInput from StaffService
 */
final readonly class StaffController
{
    public function __construct(private StaffService $service) {}

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function index(Request $request): array
    {
        $limit = $request->query('limit');
        $page = $this->service->list(
            Binding::optionalString($request->query('q')), Binding::optionalUuid($request->query('branchId')), Binding::optionalString($request->query('cursor')),
            is_string($limit) && preg_match('/^-?\d+$/', $limit) === 1 ? (int) $limit : (Binding::optionalInt($limit) ?? 50),
        );

        return ['items' => array_map(self::view(...), $page['items']), 'nextCursor' => $page['nextCursor']];
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(self::view($this->service->create(self::input($request))), 201);
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return self::view($this->service->get(strtolower($id)));
    }

    /** @return array<string, mixed> */
    public function update(Request $request, string $id): array
    {
        return self::view($this->service->update(strtolower($id), self::input($request), Versioning::expected($request)));
    }

    public function addContract(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        Binding::optionalUuid($b['id'] ?? null);
        $c = $this->service->addContract(
            strtolower($id), Binding::enum($b['kind'] ?? null, StaffService::CONTRACT_KINDS), Binding::date($b['startsOn'] ?? null),
            Binding::optionalDate($b['endsOn'] ?? null), Binding::enum($b['payBasis'] ?? null, StaffService::PAY_BASES),
            self::money($b['monthlySalary'] ?? null), self::money($b['perSessionRate'] ?? null),
        );

        return response()->json(self::contract($c), 201);
    }

    /** @return StaffInput */
    public static function input(Request $request): array
    {
        return self::fields(Binding::object($request->json()->all()));
    }

    /**
     * @param  array<string, mixed>  $b
     * @return StaffInput
     */
    public static function fields(array $b): array
    {
        Binding::optionalUuid($b['id'] ?? null);
        $teachables = ($b['teachables'] ?? null) === null ? null : array_map(static function (mixed $t): array {
            $t = Binding::object($t);

            return [Binding::uuid($t['subjectId'] ?? null), Binding::optionalUuid($t['gradeNodeId'] ?? null)];
        }, Binding::list($b['teachables']));
        $qualifications = ($b['qualifications'] ?? null) === null ? null : array_map(static function (mixed $q): array {
            $q = Binding::object($q);

            return [Binding::string($q['title'] ?? null), Binding::optionalString($q['institution'] ?? null), Binding::optionalInt($q['year'] ?? null)];
        }, Binding::list($b['qualifications']));

        return [
            'branchId' => Binding::uuid($b['branchId'] ?? null), 'fullName' => Binding::store(Binding::text($b['fullName'] ?? null)),
            'phone' => Binding::optionalString($b['phone'] ?? null), 'email' => Binding::optionalString($b['email'] ?? null),
            'jobTitle' => Binding::string($b['jobTitle'] ?? null), 'maxWeeklyPeriods' => Binding::optionalInt($b['maxWeeklyPeriods'] ?? null),
            'teachables' => $teachables, 'qualifications' => $qualifications,
        ];
    }

    /** @return array{0: int, 1: string}|null */
    private static function money(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $m = Binding::object($value);

        return [Binding::int($m['amountMinor'] ?? null), Binding::string($m['currency'] ?? null)];
    }

    /**
     * @param  StaffDetail  $d
     * @return array<string, mixed> contract `Staff`
     */
    public static function view(array $d): array
    {
        $s = $d['staff'];

        return [
            'id' => $s->id, 'branchId' => $s->branch_id, 'staffCode' => $s->staff_code, 'fullName' => Binding::show($s->full_name), 'phone' => $s->phone_e164,
            'email' => $s->email, 'jobTitle' => $s->job_title, 'maxWeeklyPeriods' => $s->max_weekly_periods,
            'teachables' => array_map(static fn (StaffTeachable $t): array => ['subjectId' => $t->subject_id, 'gradeNodeId' => $t->grade_node_id], $d['teachables']),
            'qualifications' => array_map(static fn (StaffQualification $q): array => ['title' => $q->title, 'institution' => $q->institution, 'year' => $q->year], $d['qualifications']),
            'contracts' => array_map(self::contract(...), $d['contracts']), 'currentWeeklyPeriods' => $d['currentWeeklyPeriods'], 'userId' => $s->user_id,
            'version' => $s->currentVersion(),
        ];
    }

    /** @return array<string, mixed> contract `StaffContract` */
    public static function contract(StaffContract $c): array
    {
        return [
            'id' => $c->id, 'kind' => $c->kind, 'startsOn' => $c->starts_on->toDateString(), 'endsOn' => $c->ends_on?->toDateString(), 'payBasis' => $c->pay_basis,
            'monthlySalary' => $c->monthly_minor === null ? null : ['amountMinor' => $c->monthly_minor, 'currency' => $c->currency],
            'perSessionRate' => $c->per_session_minor === null ? null : ['amountMinor' => $c->per_session_minor, 'currency' => $c->currency],
        ];
    }
}
