<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\BackOffice\BackOfficeService;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Exchange rates, expenses and payroll (Kotlin `FinanceController`, back-office part). */
final readonly class BackOfficeController
{
    public function __construct(private BackOfficeService $service) {}

    /** @return list<array<string, mixed>> */
    public function rates(): array
    {
        return $this->service->listRates();
    }

    public function createRate(Request $request): Response
    {
        $b = Binding::object($request->json()->all());
        $this->service->createRate(Binding::string($b['base'] ?? null), Binding::string($b['quote'] ?? null), Binding::string($b['rate'] ?? null), Binding::date($b['validFrom'] ?? null));

        return response()->noContent(201);
    }

    /** @return list<array<string, mixed>> */
    public function categories(): array
    {
        return $this->service->listCategories();
    }

    public function createCategory(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->service->createCategory(Binding::text($b['name'] ?? null)), 201);
    }

    /** @return list<array<string, mixed>> */
    public function expenses(Request $request): array
    {
        return $this->service->listExpenses(Binding::optionalDate($request->query('from')), Binding::optionalDate($request->query('to')));
    }

    public function createExpense(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->service->createExpense(
            Binding::uuid($b['branchId'] ?? null), Binding::uuid($b['categoryId'] ?? null), FeesController::money($b['amount'] ?? null), Binding::date($b['spentOn'] ?? null),
            Binding::optionalString($b['description'] ?? null), Binding::optionalUuid($b['attachmentFileId'] ?? null),
        ), 201);
    }

    /** @return array<string, mixed> */
    public function reviewExpense(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->service->reviewExpense(Binding::uuid($id), Binding::string($b['decision'] ?? null), Binding::optionalString($b['comment'] ?? null));
    }

    /** @return list<array<string, mixed>> */
    public function runs(): array
    {
        return $this->service->listRuns();
    }

    public function prepare(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->service->prepare(Binding::string($b['period'] ?? null), Binding::optionalUuid($b['branchId'] ?? null)), 201);
    }

    /** @return array<string, mixed> */
    public function workflow(Request $request, string $id): array
    {
        $b = Binding::object($request->json()->all());

        return $this->service->transition(Binding::uuid($id), Binding::string($b['action'] ?? null), Binding::optionalString($b['comment'] ?? null));
    }
}
