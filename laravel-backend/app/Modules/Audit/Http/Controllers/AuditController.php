<?php

declare(strict_types=1);

namespace App\Modules\Audit\Http\Controllers;

use App\Platform\Http\Input;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * `GET /api/v1/audit-events` (Kotlin `AuditController`): the context tenant's audit log, newest
 * first by id (uuid7), filtered by actor, entity, action and UTC days, in id-cursor pages.
 */
final class AuditController
{
    /** @return CursorPage<array<string, mixed>> */
    public function search(Request $request): CursorPage
    {
        $q = $request->validate([
            'actorId' => ['nullable', 'uuid'],
            'entityType' => ['nullable', 'string'],
            'entityId' => ['nullable', 'uuid'],
            'action' => ['nullable', 'string'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'cursor' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer'],
        ]);
        $n = max(1, min(200, (int) ($q['limit'] ?? 50)));
        $query = TenantDB::table('audit_audit_event');
        foreach (['actorId' => 'actor_user_id', 'entityId' => 'entity_id', 'cursor' => 'id'] as $param => $column) {
            $value = Input::string($q, $param);
            if ($value !== null) {
                $query->where($column, $param === 'cursor' ? '<' : '=', strtolower($value));
            }
        }
        foreach (['entityType' => 'entity_type', 'action' => 'action'] as $param => $column) {
            $value = Input::string($q, $param);
            if ($value !== null) {
                $query->where($column, $value);
            }
        }
        $from = Input::string($q, 'from');
        if ($from !== null) {
            $query->where('at', '>=', CarbonImmutable::parse($from, 'UTC')->startOfDay()->format('Y-m-d H:i:s.u'));
        }
        $to = Input::string($q, 'to');
        if ($to !== null) {
            $query->where('at', '<', CarbonImmutable::parse($to, 'UTC')->addDay()->startOfDay()->format('Y-m-d H:i:s.u'));
        }
        /** @var list<object{id: string, at: string, actor_user_id: ?string, support_session_id: ?string, action: string, entity_type: string, entity_id: ?string, before: ?string, after: ?string, request_id: ?string}> $rows */
        $rows = $query->orderByDesc('id')->limit($n + 1)
            ->get(['id', 'at', 'actor_user_id', 'support_session_id', 'action', 'entity_type', 'entity_id', 'before', 'after', 'request_id'])
            ->all();
        $page = array_slice($rows, 0, $n);
        $next = count($rows) > $n ? (string) $rows[$n - 1]->id : null;

        return new CursorPage(array_map(self::view(...), $page), $next);
    }

    /**
     * @param  object{id: string, at: string, actor_user_id: ?string, support_session_id: ?string, action: string, entity_type: string, entity_id: ?string, before: ?string, after: ?string, request_id: ?string}  $row
     * @return array<string, mixed> contract `AuditEvent`
     */
    private static function view(object $row): array
    {
        return [
            'id' => $row->id,
            'at' => Instant::toJson(CarbonImmutable::parse((string) $row->at, 'UTC')),
            'actorId' => $row->actor_user_id,
            'supportSessionId' => $row->support_session_id,
            'action' => $row->action,
            'entityType' => $row->entity_type,
            'entityId' => $row->entity_id,
            'before' => self::json($row->before),
            'after' => self::json($row->after),
            'requestId' => $row->request_id,
        ];
    }

    private static function json(mixed $value): mixed
    {
        if (! is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true);

        // An empty JSON object must stay an object.
        return $decoded === [] && str_starts_with(trim($value), '{') ? (object) [] : $decoded;
    }
}
