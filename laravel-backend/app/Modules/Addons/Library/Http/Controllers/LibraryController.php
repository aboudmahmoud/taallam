<?php

declare(strict_types=1);

namespace App\Modules\Addons\Library\Http\Controllers;

use App\Modules\Addons\Library\LibraryService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M34 library (Kotlin `LibraryController`). */
final readonly class LibraryController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private LibraryService $service) {}

    public function items(Request $request): JsonResponse
    {
        $limit = self::query($request, 'limit');
        if ($limit !== null && preg_match('/^-?\d+$/', $limit) !== 1) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->items(self::query($request, 'q'), self::query($request, 'cursor'), $limit === null ? null : (int) $limit));
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->service->save(null, self::item($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->service->save(Binding::uuid($id), self::item($request)));
    }

    public function copyStatus(Request $request, string $barcode): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['status'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->setCopyStatus($barcode, Binding::string($b['status'])));
    }

    public function loans(Request $request): JsonResponse
    {
        $borrower = self::query($request, 'borrowerId');

        return self::json($this->service->loans($borrower === null ? null : Binding::uuid($borrower), self::flag($request, 'overdue'), self::flag($request, 'open')));
    }

    public function lend(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['itemCopyBarcode'], $b['borrowerId'], $b['dueOn'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->lend(Binding::string($b['itemCopyBarcode']), Binding::uuid($b['borrowerId']), Binding::date($b['dueOn'])), 201);
    }

    public function giveBack(string $id): JsonResponse
    {
        return self::json($this->service->giveBack(Binding::uuid($id)));
    }

    public function settings(): JsonResponse
    {
        return self::json($this->service->settings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['finePerDay'], $b['maxLoans'])) {
            throw new MalformedBodyProblem;
        }
        $fine = Binding::object($b['finePerDay']);
        if (! isset($fine['amountMinor'], $fine['currency'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->saveSettings(Binding::int($fine['amountMinor']), Binding::string($fine['currency']), Binding::int($b['maxLoans'])));
    }

    /** @return array{title: string, authors: list<string>, isbn: string|null, language: string|null, copies: list<string>} */
    private static function item(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['title'])) {
            throw new MalformedBodyProblem;
        }

        return [
            'title' => Binding::string($b['title']), 'authors' => array_map(Binding::string(...), isset($b['authors']) ? Binding::list($b['authors']) : []),
            'isbn' => Binding::optionalString($b['isbn'] ?? null), 'language' => Binding::optionalString($b['language'] ?? null),
            'copies' => array_map(static function (mixed $c): string {
                $c = Binding::object($c);

                return isset($c['barcode']) ? Binding::string($c['barcode']) : throw new MalformedBodyProblem;
            }, isset($b['copies']) ? Binding::list($b['copies']) : []),
        ];
    }

    private static function flag(Request $request, string $name): bool
    {
        $v = self::query($request, $name);

        return match ($v) {
            null, 'false' => false,
            'true' => true,
            default => throw new MalformedBodyProblem,
        };
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);
        if ($v !== null && ! is_string($v)) {
            throw new MalformedBodyProblem;
        }

        return $v;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
