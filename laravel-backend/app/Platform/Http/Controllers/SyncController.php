<?php

declare(strict_types=1);

namespace App\Platform\Http\Controllers;

use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Sync\SyncOpCommand;
use App\Platform\Sync\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Offline sync: pull a collection since a cursor, push a batch of ops (Kotlin `SyncController`, ADR-0006). */
final readonly class SyncController
{
    public function __construct(private SyncService $sync) {}

    public function pull(Request $request, string $collection): JsonResponse
    {
        $limit = $request->query('limit');

        return response()->json($this->sync->pull(
            $collection, Binding::optionalString($request->query('since')), $limit === null ? 200 : Binding::int($limit),
        ), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    public function push(Request $request): JsonResponse
    {
        $ops = array_map(static function (mixed $raw): SyncOpCommand {
            $o = Binding::object($raw);
            if (! array_key_exists('payload', $o) || $o['payload'] === null) {
                throw new MalformedBodyProblem;
            }

            return new SyncOpCommand(
                Binding::uuid($o['opId'] ?? null), Binding::string($o['type'] ?? null), $o['payload'],
                Binding::optionalInt($o['baseVersion'] ?? null), Binding::instant($o['createdAt'] ?? null),
            );
        }, Binding::list($request->json()->all()));

        return response()->json($this->sync->push($ops), 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }
}
