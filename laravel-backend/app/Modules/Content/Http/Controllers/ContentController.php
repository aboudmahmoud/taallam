<?php

declare(strict_types=1);

namespace App\Modules\Content\Http\Controllers;

use App\Modules\Content\Homework\HomeworkService;
use App\Modules\Content\Library\ContentService;
use App\Modules\Content\Library\ContentViews;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The teaching library and homework (Kotlin `ContentController`, R6–R7).
 *
 * @phpstan-import-type ContentInput from ContentService
 * @phpstan-import-type HomeworkInput from HomeworkService
 */
final readonly class ContentController
{
    public function __construct(private ContentService $content, private HomeworkService $homework, private ContentViews $views) {}

    public function list(Request $request): JsonResponse
    {
        return self::json($this->content->list(
            Binding::optionalUuid($request->query('subjectId')), Binding::optionalUuid($request->query('lessonId')), Binding::optionalString($request->query('q')),
            Binding::optionalString($request->query('cursor')), Binding::optionalInt($request->query('limit')),
        ));
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->content->create(self::contentInput($request)), 201);
    }

    public function get(Request $request, string $id): JsonResponse
    {
        $id = Binding::uuid($id);
        $dto = $this->content->get($id, Binding::optionalInt($request->query('version')));
        $this->views->record($id);

        return self::json($dto);
    }

    public function save(Request $request, string $id): JsonResponse
    {
        return self::json($this->content->saveDraft(Binding::uuid($id), self::contentInput($request), Versioning::expected($request)));
    }

    public function delete(string $id): Response
    {
        $this->content->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->content->publish(Binding::uuid($id), self::uuids($b['classIds'] ?? null), Binding::optionalInstant($b['visibleFrom'] ?? null)));
    }

    public function unpublish(string $id): Response
    {
        $this->content->unpublish(Binding::uuid($id));

        return response()->noContent();
    }

    public function share(Request $request, string $id): Response
    {
        $b = Binding::object($request->json()->all());
        $this->content->share(Binding::uuid($id), Binding::uuid($b['teacherId'] ?? null), Binding::enum($b['mode'] ?? null, ContentService::SHARE_MODES));

        return response()->noContent();
    }

    public function unshare(string $id, string $teacherId): Response
    {
        $this->content->unshare(Binding::uuid($id), Binding::uuid($teacherId));

        return response()->noContent();
    }

    public function copy(string $id): JsonResponse
    {
        return self::json($this->content->copy(Binding::uuid($id)), 201);
    }

    public function offlinePackage(string $id): JsonResponse
    {
        $id = Binding::uuid($id);
        $dto = $this->content->offlinePackage($id);
        $this->views->record($id);

        return self::json($dto);
    }

    public function homeworkList(Request $request): JsonResponse
    {
        $status = $request->query('status');

        return self::json($this->homework->list(
            Binding::optionalUuid($request->query('classId')), Binding::optionalUuid($request->query('studentId')),
            $status === null ? null : Binding::enum($status, HomeworkService::STATUSES),
            Binding::optionalString($request->query('cursor')), Binding::optionalInt($request->query('limit')),
        ));
    }

    public function createHomework(Request $request): JsonResponse
    {
        return self::json($this->homework->create(self::homeworkInput($request)), 201);
    }

    public function getHomework(string $id): JsonResponse
    {
        return self::json($this->homework->get(Binding::uuid($id)));
    }

    public function updateHomework(Request $request, string $id): JsonResponse
    {
        return self::json($this->homework->update(Binding::uuid($id), self::homeworkInput($request), Versioning::expected($request)));
    }

    public function deleteHomework(string $id): Response
    {
        $this->homework->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function submissions(string $id): JsonResponse
    {
        return self::json($this->homework->submissionsOf(Binding::uuid($id)));
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->homework->submit(
            Binding::uuid($id), Binding::optionalString($b['text'] ?? null), self::uuids($b['fileIds'] ?? []), Binding::optionalUuid($b['studentId'] ?? null),
        ), 201);
    }

    public function grade(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->homework->grade(
            Binding::uuid($id), self::optionalDecimal($b['marks'] ?? null), self::optionalDoc($b['feedback'] ?? null), Binding::optionalBool($b['returnForRevision'] ?? null) ?? false,
        ));
    }

    /** @return ContentInput */
    private static function contentInput(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return [
            'title' => Binding::text($b['title'] ?? null), 'kind' => Binding::enum($b['kind'] ?? null, ContentService::KINDS), 'subjectId' => Binding::uuid($b['subjectId'] ?? null),
            'unitId' => Binding::optionalUuid($b['unitId'] ?? null), 'lessonId' => Binding::optionalUuid($b['lessonId'] ?? null), 'body' => self::optionalDoc($b['body'] ?? null),
            'fileIds' => self::uuids($b['fileIds'] ?? []), 'videoUrl' => Binding::optionalString($b['videoUrl'] ?? null),
        ];
    }

    /** @return HomeworkInput */
    private static function homeworkInput(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        $policy = $b['latePolicy'] ?? null;

        return [
            'teachingAssignmentId' => Binding::uuid($b['teachingAssignmentId'] ?? null), 'title' => Binding::text($b['title'] ?? null),
            'body' => self::optionalDoc($b['body'] ?? null), 'fileIds' => self::uuids($b['fileIds'] ?? []), 'dueAt' => Binding::instant($b['dueAt'] ?? null),
            'maxMarks' => self::optionalDecimal($b['maxMarks'] ?? null), 'latePolicy' => $policy === null ? null : Binding::enum($policy, HomeworkService::LATE_POLICIES),
            'latePenaltyPctPerDay' => self::optionalDecimal($b['latePenaltyPctPerDay'] ?? null), 'allowResubmit' => Binding::optionalBool($b['allowResubmit'] ?? null),
            'targetClassIds' => ($b['targetClassIds'] ?? null) === null ? null : self::uuids($b['targetClassIds']),
            'targetStudentIds' => ($b['targetStudentIds'] ?? null) === null ? null : self::uuids($b['targetStudentIds']),
        ];
    }

    /** @return list<string> */
    private static function uuids(mixed $value): array
    {
        return array_map(static fn (mixed $v): string => strtolower(Binding::uuid($v)), Binding::list($value ?? []));
    }

    /** A JSON number (or numeric string) as a decimal string, as Jackson binds `BigDecimal`. */
    private static function optionalDecimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return is_float($value) ? rtrim(rtrim(sprintf('%.10F', $value), '0'), '.') : (string) $value;
        }
        throw new MalformedBodyProblem;
    }

    /** @return array<string, mixed>|null */
    private static function optionalDoc(mixed $value): ?array
    {
        return $value === null ? null : Binding::object($value);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        if ($data instanceof CursorPage) {
            $data = $data->jsonSerialize();
        }

        return response()->json($data, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
