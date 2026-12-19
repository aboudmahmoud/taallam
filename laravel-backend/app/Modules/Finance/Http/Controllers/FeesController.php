<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Fees\FeeService;
use App\Modules\Finance\Settings\FinanceSettingsService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Jobs\JobView;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Fee catalogue, structures, discounts, invoices, ledger and settings (Kotlin `FinanceController`, first half). */
final readonly class FeesController
{
    public function __construct(private FeeService $fees, private Billing $billing, private FinanceSettingsService $settings) {}

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        return $this->fees->listItems();
    }

    public function createItem(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->fees->createItem(
            Binding::string($b['code'] ?? null), Binding::text($b['name'] ?? null), Binding::enum($b['kind'] ?? null, FeeService::KINDS),
            Binding::optionalBool($b['optional'] ?? null), Binding::optionalBool($b['taxable'] ?? null),
        ), 201);
    }

    /** @return list<array<string, mixed>> */
    public function structures(Request $request): array
    {
        return $this->fees->listStructures(Binding::optionalUuid($request->query('academicYearId')));
    }

    public function createStructure(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->fees->createStructure([
            'academicYearId' => Binding::uuid($b['academicYearId'] ?? null), 'gradeNodeId' => Binding::uuid($b['gradeNodeId'] ?? null),
            'name' => Binding::text($b['name'] ?? null), 'currency' => Binding::string($b['currency'] ?? null),
            'status' => ($b['status'] ?? null) === null ? null : Binding::enum($b['status'], FeeService::STRUCTURE_STATUSES),
            'lines' => array_map(static function (mixed $l): array {
                $l = Binding::object($l);

                return ['feeItemId' => Binding::uuid($l['feeItemId'] ?? null), 'amount' => self::money($l['amount'] ?? null)];
            }, Binding::list($b['lines'] ?? null)),
            'installmentPlans' => array_map(static function (mixed $p): array {
                $p = Binding::object($p);

                return [
                    'name' => Binding::text($p['name'] ?? null), 'isDefault' => Binding::optionalBool($p['isDefault'] ?? null),
                    'installments' => array_map(static function (mixed $x): array {
                        $x = Binding::object($x);

                        return ['dueOn' => Binding::date($x['dueOn'] ?? null), 'sharePct' => self::decimal($x['sharePct'] ?? null)];
                    }, Binding::list($p['installments'] ?? null)),
                ];
            }, Binding::list($b['installmentPlans'] ?? null)),
        ]), 201);
    }

    public function assign(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $job = $this->fees->assign(
            Binding::uuid($id), Binding::uuid($b['installmentPlanId'] ?? null), self::optionalUuids($b['studentIds'] ?? null), self::optionalUuids($b['classIds'] ?? null),
            self::optionalUuids($b['optionalFeeItemIds'] ?? null),
        );

        return self::accepted($job);
    }

    /** @return list<array<string, mixed>> */
    public function rules(): array
    {
        return $this->fees->listRules();
    }

    public function createRule(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $conditions = $b['conditions'] ?? null;

        return response()->json($this->fees->createRule(
            Binding::enum($b['kind'] ?? null, FeeService::DISCOUNT_KINDS), Binding::text($b['name'] ?? null), Binding::enum($b['valueType'] ?? null, FeeService::VALUE_TYPES),
            self::decimal($b['value'] ?? null), $conditions === null ? null : Binding::object($conditions), self::optionalUuids($b['feeItemIds'] ?? null),
            Binding::optionalBool($b['requiresApproval'] ?? null),
        ), 201);
    }

    /** @return list<array<string, mixed>> */
    public function grants(Request $request): array
    {
        $status = $request->query('status');

        return $this->fees->listGrants($status === null ? null : Binding::enum($status, FeeService::GRANT_STATUSES));
    }

    public function requestGrant(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $amount = $b['amount'] ?? null;

        return response()->json($this->fees->requestGrant(
            Binding::uuid($b['studentId'] ?? null), Binding::uuid($b['ruleId'] ?? null), $amount === null ? null : self::money($amount), Binding::optionalString($b['justification'] ?? null),
        ), 201);
    }

    /** @return array<string, mixed> */
    public function reviewGrant(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->fees->reviewGrant(Binding::uuid($id), Binding::string($b['decision'] ?? null), Binding::optionalString($b['comment'] ?? null));
    }

    /** @return array<string, mixed> */
    public function ledger(string $id): array
    {
        return $this->billing->ledgerOf(Binding::uuid($id));
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function invoices(Request $request): array
    {
        $status = $request->query('status');
        $cursor = $request->query('cursor');

        return $this->billing->list(
            Binding::optionalUuid($request->query('studentId')), $status === null ? null : Binding::enum($status, Billing::STATUSES),
            is_string($cursor) ? $cursor : null, Binding::optionalInt($request->query('limit')),
        );
    }

    public function createInvoice(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->billing->createAdHoc(
            Binding::uuid($b['studentId'] ?? null), Binding::date($b['dueOn'] ?? null), Binding::optionalDate($b['issuedOn'] ?? null),
            array_map(static function (mixed $l): array {
                $l = Binding::object($l);

                return ['feeItemId' => Binding::uuid($l['feeItemId'] ?? null), 'description' => Binding::optionalText($l['description'] ?? null), 'amount' => self::money($l['amount'] ?? null)];
            }, Binding::list($b['lines'] ?? null)),
        ), 201);
    }

    /** @return array<string, mixed> */
    public function getSettings(): array
    {
        return $this->settings->get();
    }

    /** @return array<string, mixed> */
    public function putSettings(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return $this->settings->put(
            self::money($b['lateFee'] ?? null), Binding::int($b['lateFeeGraceDays'] ?? null), Binding::int($b['reminderDaysBefore'] ?? null),
            Binding::optionalString($b['receiptFooter'] ?? null),
        );
    }

    /** @return array{amountMinor: int, currency: string} */
    public static function money(mixed $value): array
    {
        $m = Binding::object($value);
        $minor = $m['amountMinor'] ?? null;
        if (! is_int($minor)) {
            throw new MalformedBodyProblem;
        }

        return ['amountMinor' => $minor, 'currency' => Binding::string($m['currency'] ?? null)];
    }

    /** A JSON number (or numeric string) as an exact decimal. */
    public static function decimal(mixed $value): BigDecimal
    {
        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            throw new MalformedBodyProblem;
        }
        try {
            return BigDecimal::of(is_float($value) ? self::floatText($value) : (string) $value);
        } catch (MathException) {
            throw new MalformedBodyProblem;
        }
    }

    /** @return list<string>|null */
    public static function optionalUuids(mixed $value): ?array
    {
        return $value === null ? null : array_map(Binding::uuid(...), Binding::list($value));
    }

    public static function accepted(JobView $job): JsonResponse
    {
        return response()->json($job, 202)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    /** Shortest decimal text of a float (33.33, not 33.329999…). */
    private static function floatText(float $f): string
    {
        $s = json_encode($f, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return str_contains($s, 'E') || str_contains($s, 'e') ? sprintf('%.17F', $f) : $s;
    }
}
