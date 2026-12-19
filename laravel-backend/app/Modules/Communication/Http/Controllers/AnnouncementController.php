<?php

declare(strict_types=1);

namespace App\Modules\Communication\Http\Controllers;

use App\Modules\Communication\Announcements\AnnouncementService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Announcements of the office (M25, Kotlin `AnnouncementController`). */
final readonly class AnnouncementController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private AnnouncementService $service) {}

    public function list(): JsonResponse
    {
        return response()->json($this->service->list(), 200, [], self::JSON);
    }

    public function send(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['title'], $b['body'], $b['audience'])) {
            throw new MalformedBodyProblem;
        }
        $aud = Binding::object($b['audience']);
        $strings = static fn (mixed $v): array => array_values(array_unique(array_map(Binding::string(...), $v === null ? [] : Binding::list($v))));
        $ids = static fn (mixed $v): array => array_values(array_unique(ChatController::ids($v)));

        return response()->json($this->service->send([
            'title' => self::text($b['title']), 'body' => self::text($b['body']),
            'audience' => [
                'roles' => $strings($aud['roles'] ?? null), 'branchIds' => $ids($aud['branchIds'] ?? null), 'gradeNodeIds' => $ids($aud['gradeNodeIds'] ?? null),
                'classIds' => $ids($aud['classIds'] ?? null), 'userIds' => $ids($aud['userIds'] ?? null),
            ],
            'channels' => array_values(array_unique(array_map(static fn (mixed $x): string => Binding::enum($x, ['PUSH', 'IN_APP', 'EMAIL', 'SMS', 'WHATSAPP']),
                isset($b['channels']) ? Binding::list($b['channels']) : []))),
            'critical' => Binding::optionalBool($b['critical'] ?? null) ?? false, 'scheduledAt' => Binding::optionalInstant($b['scheduledAt'] ?? null),
            'postToConversationId' => Binding::optionalUuid($b['postToConversationId'] ?? null),
        ]), 202, [], self::JSON);
    }

    /** @return array{ar: string, en: string|null} */
    private static function text(mixed $v): array
    {
        $o = Binding::object($v);
        if (! array_key_exists('ar', $o)) {
            throw new MalformedBodyProblem;
        }

        return ['ar' => Binding::string($o['ar']), 'en' => Binding::optionalString($o['en'] ?? null)];
    }
}
