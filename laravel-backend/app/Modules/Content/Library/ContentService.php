<?php

declare(strict_types=1);

namespace App\Modules\Content\Library;

use App\Modules\Academic\AcademicApi;
use App\Modules\Content\Events\ContentPublished;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\ContentVersion;
use App\Modules\Content\Models\Publication;
use App\Modules\Content\Models\Share;
use App\Modules\Content\Support\ContentAccess;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Api\StoredFile;
use App\Modules\Files\FilesApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\RichText\RichDocs;
use App\Platform\Search\ArabicNormalizer;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * R6.1–R6.3 (Kotlin `ContentService`). Teachers own their items; office roles see their branches' items. Students and
 * parents only ever see the published version of items published to their class, from the publication's visible time.
 *
 * @phpstan-type ContentInput array{title: array{ar: string, en: string|null}, kind: string, subjectId: string, unitId: string|null, lessonId: string|null, body: array<string, mixed>|null, fileIds: list<string>, videoUrl: string|null}
 * @phpstan-type Shown array{title: array<array-key, mixed>, kind: string, body: array<string, mixed>|null, fileIds: list<string>, videoUrl: string|null, number: int|null}
 */
final readonly class ContentService
{
    public const array KINDS = ['DOC', 'PDF', 'VIDEO_LINK', 'FILE'];

    public const array SHARE_MODES = ['VIEW', 'COPY'];

    public function __construct(
        private ContentAccess $access,
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private FilesApi $files,
        private OutboxWriter $outbox,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    /** @return list<string> */
    private function studentClasses(): array
    {
        $students = $this->access->callerStudents();

        return $students === null || $students === [] ? [] : array_values(array_unique(array_values($this->people->currentClasses($students))));
    }

    /** @return list<Publication> */
    private function publications(string $itemId): array
    {
        return array_values(Publication::query()->where('item_id', $itemId)->get()->all());
    }

    /**
     * How the caller may see the item, or null when they may not.
     *
     * @param  list<Publication>|null  $pubs
     */
    private function viewOf(ContentItem $item, ?array $pubs = null): ?ContentView
    {
        $students = $this->access->callerStudents();
        if ($students !== null) {
            if ($item->published_version === null) {
                return null;
            }
            $classes = $this->studentClasses();
            $now = $this->access->now();
            $first = null;
            foreach ($pubs ?? $this->publications($item->id) as $p) {
                if (in_array($p->class_section_id, $classes, true) && ! $p->visible_from->isAfter($now) && ($first === null || $p->visible_from->isBefore($first))) {
                    $first = $p->visible_from;
                }
            }

            return $first === null ? null : ContentView::learner($first);
        }
        $me = $this->access->callerTeacherId();
        if ($me !== null && $me === $item->owner_teacher_id) {
            return ContentView::staff(true, null);
        }
        if ($this->access->isOffice() && $this->access->officeSees($item->branch_id, $item->subject_id)) {
            return ContentView::staff(true, null);
        }
        if ($me !== null) {
            $share = Share::query()->where('item_id', $item->id)->where('teacher_id', $me)->first();
            if ($share !== null) {
                return ContentView::staff(false, $share->mode);
            }
            // Teachers of a class also see what is published to it (a co-teacher or substitute).
            if ($item->published_version !== null) {
                $mine = $this->teacherClasses($me, null);
                foreach ($pubs ?? $this->publications($item->id) as $p) {
                    if (in_array($p->class_section_id, $mine, true)) {
                        return ContentView::staff(false, 'VIEW');
                    }
                }
            }
        }

        return null;
    }

    /** @return list<string> classes the teacher teaches today, optionally in one subject */
    private function teacherClasses(?string $teacher, ?string $subjectId): array
    {
        $out = [];
        foreach ($this->curriculum->activeAssignments($this->access->today(), $teacher) as $a) {
            if ($a->classSectionId !== null && ($subjectId === null || $a->subjectId === $subjectId)) {
                $out[] = $a->classSectionId;
            }
        }

        return array_values(array_unique($out));
    }

    private function load(string $id): ContentItem
    {
        return ContentItem::query()->find($id) ?? throw new NotFoundProblem('ContentItem', $id);
    }

    private function loadEditable(string $id): ContentItem
    {
        $item = $this->load($id);
        $v = $this->viewOf($item);
        if ($v === null || ! $v->isStaff()) {
            throw new NotFoundProblem('ContentItem', $id);
        }
        if (! $v->canEdit) {
            throw new DomainProblem('content-read-only', 'This item is shared with you to view or copy, not to edit');
        }

        return $item;
    }

    /** @return CursorPage<array<string, mixed>> */
    public function list(?string $subjectId, ?string $lessonId, ?string $q, ?string $cursor, ?int $limit): CursorPage
    {
        $size = max(1, min(200, $limit ?? 50));
        if ($cursor !== null && ! Str::isUuid($cursor)) {
            throw new DomainProblem('invalid-cursor', 'Malformed cursor');
        }
        $students = $this->access->callerStudents();
        $query = ContentItem::query();
        if ($students !== null) {
            $query->whereIn('id', Publication::query()->whereIn('class_section_id', $this->studentClasses())->select('item_id'));
        }
        if ($subjectId !== null) {
            $query->where('subject_id', $subjectId);
        }
        if ($lessonId !== null) {
            $query->where('lesson_id', $lessonId);
        }
        /** @var list<ContentItem> $candidates */
        $candidates = array_values($query->get()->all());
        $pubsByItem = [];
        if ($candidates !== []) {
            foreach (Publication::query()->whereIn('item_id', array_map(static fn (ContentItem $i): string => $i->id, $candidates))->get() as $p) {
                $pubsByItem[$p->item_id][] = $p;
            }
        }
        $needle = $q === null ? '' : ArabicNormalizer::text($q);
        $visible = [];
        foreach ($candidates as $item) {
            $view = $this->viewOf($item, $pubsByItem[$item->id] ?? []);
            if ($view === null) {
                continue;
            }
            if ($needle !== '') {
                $title = $this->shown($item, $view)['title'];
                $text = ArabicNormalizer::text((($title['ar'] ?? '')).' '.(($title['en'] ?? '')));
                if (! str_contains($text, $needle)) {
                    continue;
                }
            }
            $visible[] = [$item, $view];
        }
        usort($visible, static fn (array $a, array $b): int => [$b[0]->updated_at, $a[0]->id] <=> [$a[0]->updated_at, $b[0]->id]);
        $start = 0;
        if ($cursor !== null) {
            foreach ($visible as $i => $pair) {
                if ($pair[0]->id === strtolower($cursor)) {
                    $start = $i + 1;
                    break;
                }
            }
        }
        $page = array_slice($visible, $start, $size + 1);
        $shown = array_slice($page, 0, $size);
        $last = $shown === [] ? null : $shown[count($shown) - 1][0]->id;

        return new CursorPage(
            array_map(fn (array $pair): array => $this->dto($pair[0], $pair[1], $pubsByItem[$pair[0]->id] ?? [], false), $shown),
            count($page) > $size ? $last : null,
        );
    }

    /** @return array<string, mixed> */
    public function get(string $id, ?int $versionNumber): array
    {
        $item = $this->load($id);
        $pubs = $this->publications($item->id);
        $view = $this->viewOf($item, $pubs) ?? throw new NotFoundProblem('ContentItem', $id);
        if ($versionNumber !== null) {
            if (! $view->isStaff() && $versionNumber !== $item->published_version) {
                throw new NotFoundProblem('ContentVersion', $id);
            }
            $v = ContentVersion::query()->where('item_id', $item->id)->where('number', $versionNumber)->first() ?? throw new NotFoundProblem('ContentVersion', $id);

            return $this->dto($item, $view, $pubs, true, $v);
        }

        return $this->dto($item, $view, $pubs, true);
    }

    /**
     * @param  ContentInput  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        return TenantDB::transaction(function () use ($b): array {
            [$teacher, $branch] = $this->author('Only staff members can author content');
            $this->validate($b, []);
            if (! $this->access->isOffice()) {
                $this->requireTeachesSubject($teacher, $b['subjectId']);
            }
            $item = ContentItem::query()->create([
                'owner_teacher_id' => $teacher, 'branch_id' => $branch, 'subject_id' => $b['subjectId'], 'unit_id' => $b['unitId'], 'lesson_id' => $b['lessonId'],
                'kind' => $b['kind'], 'title' => Binding::store($b['title']), 'body' => $b['body'], 'file_ids' => self::distinct($b['fileIds']),
                'video_url' => $b['videoUrl'] === null ? null : trim($b['videoUrl']), 'draft_changed' => true,
            ]);
            $this->audit->record('content.item.create', 'ContentItem', $item->id);

            return $this->dto($item, ContentView::staff(true, null), [], true);
        });
    }

    /**
     * @param  ContentInput  $b
     * @return array<string, mixed>
     */
    public function saveDraft(string $id, array $b, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $b, $expected): array {
            $item = $this->loadEditable($id);
            $item->checkVersion($expected);
            $this->validate($b, [...$item->file_ids, ...RichDocs::fileIds($item->body)]);
            $item->fill([
                'subject_id' => $b['subjectId'], 'unit_id' => $b['unitId'], 'lesson_id' => $b['lessonId'], 'kind' => $b['kind'], 'title' => Binding::store($b['title']),
                'body' => $b['body'], 'file_ids' => self::distinct($b['fileIds']), 'video_url' => $b['videoUrl'] === null ? null : trim($b['videoUrl']), 'draft_changed' => true,
            ]);
            $item->isDirty() ? $item->save() : $item->touch();

            return $this->dto($item, ContentView::staff(true, null), $this->publications($item->id), true);
        });
    }

    /**
     * Snapshots the draft as a new immutable version (unless unchanged) and publishes it to exactly `$classIds`.
     *
     * @param  list<string>  $classIds
     * @return array<string, mixed>
     */
    public function publish(string $id, array $classIds, ?CarbonImmutable $visibleFrom): array
    {
        return TenantDB::transaction(function () use ($id, $classIds, $visibleFrom): array {
            $item = $this->loadEditable($id);
            if ($classIds === []) {
                throw new DomainProblem('classes-required', 'Choose at least one class');
            }
            $classIds = self::distinct($classIds);
            $classes = $this->academic->classes($classIds);
            foreach ($classIds as $c) {
                if (! isset($classes[$c])) {
                    throw new NotFoundProblem('ClassSection', $c);
                }
            }
            if ($this->access->isOffice()) {
                foreach ($classes as $c) {
                    if (! $this->access->officeSees($c->branchId, $item->subject_id)) {
                        throw new NotFoundProblem('ClassSection', $c->id);
                    }
                }
            } else {
                $mine = $this->teacherClasses($this->access->callerTeacherId(), $item->subject_id);
                foreach ($classIds as $c) {
                    if (! in_array($c, $mine, true)) {
                        throw new DomainProblem('class-not-taught', 'You do not teach this subject in one of the classes', ['classId' => $c]);
                    }
                }
            }
            $known = [...$item->file_ids, ...RichDocs::fileIds($item->body)];
            $this->validate([
                'title' => ['ar' => (string) ($item->title['ar'] ?? ''), 'en' => $item->title['en'] ?? null], 'kind' => $item->kind, 'subjectId' => $item->subject_id,
                'unitId' => $item->unit_id, 'lessonId' => $item->lesson_id, 'body' => $item->body, 'fileIds' => $item->file_ids, 'videoUrl' => $item->video_url,
            ], $known);
            $now = $this->access->now();
            if ($item->draft_changed || $item->published_version === null) {
                $next = ($item->published_version ?? 0) + 1;
                ContentVersion::query()->create([
                    'item_id' => $item->id, 'number' => $next, 'kind' => $item->kind, 'title' => $item->title, 'body' => $item->body, 'file_ids' => $item->file_ids,
                    'video_url' => $item->video_url, 'published_at' => $now, 'published_by' => $this->context->require()->userId,
                ]);
                $item->published_version = $next;
                $item->draft_changed = false;
            }
            $from = $visibleFrom ?? $now;
            $existing = [];
            foreach ($this->publications($item->id) as $p) {
                $existing[$p->class_section_id] = $p;
            }
            foreach ($existing as $classId => $p) {
                if (! in_array($classId, $classIds, true)) {
                    $p->delete();
                }
            }
            foreach ($classIds as $c) {
                if (isset($existing[$c])) {
                    $existing[$c]->visible_from = $from;
                    $existing[$c]->save();
                } else {
                    Publication::query()->create(['item_id' => $item->id, 'class_section_id' => $c, 'visible_from' => $from]);
                }
            }
            $item->isDirty() ? $item->save() : $item->touch();
            $this->outbox->record(new ContentPublished($this->context->tenantId(), $item->id, (int) $item->published_version, $classIds, Binding::show($item->title) ?? ['ar' => '', 'en' => null], $from));
            $this->audit->record('content.item.publish', 'ContentItem', $item->id, after: ['version' => $item->published_version, 'classIds' => $classIds]);

            return $this->dto($item, ContentView::staff(true, null), $this->publications($item->id), true);
        });
    }

    public function unpublish(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $item = $this->loadEditable($id);
            foreach ($this->publications($item->id) as $p) {
                $p->delete();
            }
            $this->audit->record('content.item.unpublish', 'ContentItem', $item->id);
        });
    }

    public function share(string $id, string $teacherId, string $mode): void
    {
        TenantDB::transaction(function () use ($id, $teacherId, $mode): void {
            $item = $this->loadEditable($id);
            if ($teacherId === $item->owner_teacher_id) {
                throw new DomainProblem('share-self', 'The owner already has the item');
            }
            $staff = $this->people->staff([$teacherId])[$teacherId] ?? throw new NotFoundProblem('Staff', $teacherId);
            if ($staff->branchId !== $item->branch_id && ! $this->access->officeSees($staff->branchId, $item->subject_id) && $this->access->callerTeacherId() !== $item->owner_teacher_id) {
                throw new NotFoundProblem('Staff', $teacherId);
            }
            $share = Share::query()->where('item_id', $item->id)->where('teacher_id', $teacherId)->first();
            if ($share !== null) {
                $share->mode = $mode;
                $share->save();
            } else {
                Share::query()->create(['item_id' => $item->id, 'teacher_id' => $teacherId, 'mode' => $mode]);
            }
            $this->audit->record('content.item.share', 'ContentItem', $item->id, after: ['teacherId' => $teacherId, 'mode' => $mode]);
        });
    }

    public function unshare(string $id, string $teacherId): void
    {
        TenantDB::transaction(function () use ($id, $teacherId): void {
            $item = $this->loadEditable($id);
            $share = Share::query()->where('item_id', $item->id)->where('teacher_id', $teacherId)->first() ?? throw new NotFoundProblem('Share', $teacherId);
            $share->delete();
        });
    }

    /**
     * A teacher holding a COPY share (or the owner) takes their own draft copy.
     *
     * @return array<string, mixed>
     */
    public function copy(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $item = $this->load($id);
            $view = $this->viewOf($item);
            if ($view === null || ! $view->isStaff()) {
                throw new NotFoundProblem('ContentItem', $id);
            }
            if (! $view->canEdit && $view->share !== 'COPY') {
                throw new DomainProblem('copy-not-allowed', 'This item is shared to view only');
            }
            [$teacher, $branch] = $this->author('Only staff members can copy content');
            $copy = ContentItem::query()->create([
                'owner_teacher_id' => $teacher, 'branch_id' => $branch, 'subject_id' => $item->subject_id, 'unit_id' => $item->unit_id, 'lesson_id' => $item->lesson_id,
                'kind' => $item->kind, 'title' => $item->title, 'body' => $item->body, 'file_ids' => $item->file_ids, 'video_url' => $item->video_url,
                'draft_changed' => true, 'copied_from' => $item->id,
            ]);
            $this->audit->record('content.item.copy', 'ContentItem', $copy->id, after: ['from' => $item->id]);

            return $this->dto($copy, ContentView::staff(true, null), [], true);
        });
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $item = $this->loadEditable($id);
            foreach ($this->publications($item->id) as $p) {
                $p->delete();
            }
            foreach (Share::query()->where('item_id', $item->id)->get() as $s) {
                $s->delete();
            }
            $item->delete();
            $this->audit->record('content.item.delete', 'ContentItem', $item->id);
        });
    }

    /**
     * R6.3: what a phone needs to read the published version offline, with short-lived download links.
     *
     * @return array<string, mixed>
     */
    public function offlinePackage(string $id): array
    {
        $item = $this->load($id);
        if ($this->viewOf($item) === null) {
            throw new NotFoundProblem('ContentItem', $id);
        }
        $number = $item->published_version ?? throw new DomainProblem('not-published', 'Only published content can be downloaded');
        $v = ContentVersion::query()->where('item_id', $item->id)->where('number', $number)->first() ?? throw new NotFoundProblem('ContentVersion', $id);
        $ids = self::distinct([...$v->file_ids, ...RichDocs::fileIds($v->body)]);
        $infos = $this->files->infos($ids);
        $expires = null;
        $assets = [];
        foreach ($ids as $fid) {
            $info = $infos[$fid] ?? null;
            $link = $info === null ? null : $this->files->signedLink($fid);
            if ($info === null || $link === null) {
                continue;
            }
            $at = CarbonImmutable::instance($link->expiresAt);
            $expires = $expires === null || $at->isBefore($expires) ? $at : $expires;
            $assets[] = ['fileId' => $fid, 'fileName' => $info->fileName, 'mime' => $info->mime, 'url' => $link->url, 'sha256' => $info->sha256, 'size' => $info->size];
        }

        return [
            'contentId' => $item->id, 'version' => $number, 'title' => Binding::show($v->title), 'kind' => $v->kind, 'body' => $v->body, 'videoUrl' => $v->video_url,
            'assets' => $assets, 'expiresAt' => $expires === null ? null : Instant::toJson($expires),
        ];
    }

    /**
     * Called by the file access resolver: may the caller read a file attached to one of the items? Null when none uses it.
     *
     * @param  list<string>  $itemIds
     */
    public function canReadFile(array $itemIds): ?bool
    {
        if ($itemIds === []) {
            return null;
        }
        foreach (ContentItem::query()->whereIn('id', $itemIds)->get() as $item) {
            if ($this->viewOf($item) !== null) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string} the caller's staff id and branch */
    private function author(string $message): array
    {
        $teacher = $this->access->callerTeacherId() ?? throw new DomainProblem('teacher-required', $message);
        $branch = $this->people->staff([$teacher])[$teacher]->branchId ?? throw new DomainProblem('teacher-required', $message);

        return [$teacher, $branch];
    }

    /** @return Shown */
    private function shown(ContentItem $item, ContentView $view, ?ContentVersion $version = null): array
    {
        if ($version === null && $item->published_version !== null && (! $view->isStaff() || ! $view->canEdit)) {
            $version = ContentVersion::query()->where('item_id', $item->id)->where('number', $item->published_version)->first();
        }
        if ($version !== null) {
            return ['title' => $version->title, 'kind' => $version->kind, 'body' => $version->body, 'fileIds' => $version->file_ids, 'videoUrl' => $version->video_url, 'number' => $version->number];
        }

        return ['title' => $item->title, 'kind' => $item->kind, 'body' => $item->body, 'fileIds' => $item->file_ids, 'videoUrl' => $item->video_url, 'number' => null];
    }

    /**
     * @param  list<Publication>  $pubs
     * @return array<string, mixed>
     */
    private function dto(ContentItem $item, ContentView $view, array $pubs, bool $withBody, ?ContentVersion $version = null): array
    {
        $shown = $this->shown($item, $view, $version);
        $attachments = null;
        if ($withBody) {
            $attachments = $this->attachments(self::distinct([...$shown['fileIds'], ...RichDocs::fileIds($shown['body'])]));
        }
        $learner = ! $view->isStaff();
        $current = ($item->published_version ?? 0) + ($item->draft_changed || $item->published_version === null ? 1 : 0);
        $visibleFrom = $learner ? $view->visibleFrom : null;
        if (! $learner) {
            foreach ($pubs as $p) {
                $visibleFrom = $visibleFrom === null || $p->visible_from->isBefore($visibleFrom) ? $p->visible_from : $visibleFrom;
            }
        }
        $shares = null;
        if ($view->canEdit) {
            $shares = array_values(Share::query()->where('item_id', $item->id)->oldest()->get()->map(static fn (Share $s): array => ['teacherId' => $s->teacher_id, 'mode' => $s->mode])->all());
        }

        return [
            'id' => $item->id, 'title' => Binding::show($shown['title']), 'kind' => $shown['kind'], 'subjectId' => $item->subject_id, 'unitId' => $item->unit_id,
            'lessonId' => $item->lesson_id, 'body' => $withBody ? $shown['body'] : null, 'fileIds' => $shown['fileIds'], 'videoUrl' => $shown['videoUrl'],
            'ownerTeacherId' => $item->owner_teacher_id, 'currentVersion' => $learner ? $item->published_version : $current, 'publishedVersion' => $item->published_version,
            'shownVersion' => $shown['number'], 'publishedTo' => $learner ? [] : array_map(static fn (Publication $p): string => $p->class_section_id, $pubs),
            'visibleFrom' => $visibleFrom === null ? null : Instant::toJson($visibleFrom), 'shares' => $shares, 'attachments' => $attachments,
            'canEdit' => $view->canEdit, 'version' => $item->currentVersion(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public function attachments(array $ids): array
    {
        $infos = $this->files->infos($ids);
        $out = [];
        foreach ($ids as $fid) {
            $info = $infos[$fid] ?? null;
            if ($info !== null) {
                $out[] = ['fileId' => $fid, 'fileName' => $info->fileName, 'mime' => $info->mime, 'size' => $info->size, 'url' => $this->files->signedUrl($fid)];
            }
        }

        return $out;
    }

    private function requireTeachesSubject(string $teacher, string $subjectId): void
    {
        foreach ($this->curriculum->activeAssignments($this->access->today(), $teacher) as $a) {
            if ($a->subjectId === $subjectId) {
                return;
            }
        }
        throw new DomainProblem('subject-not-taught', 'You can author content only for subjects you teach');
    }

    /**
     * `$known` are files the item already used (a copy keeps the original author's files); new ones must be the caller's uploads.
     *
     * @param  ContentInput  $b
     * @param  list<string>  $known
     */
    private function validate(array $b, array $known): void
    {
        self::validateTitle($b['title']);
        if ($this->academic->subject($b['subjectId']) === null) {
            throw new NotFoundProblem('Subject', $b['subjectId']);
        }
        if ($b['unitId'] !== null) {
            $unit = $this->curriculum->units([$b['unitId']])[$b['unitId']] ?? throw new NotFoundProblem('Unit', $b['unitId']);
            if ($unit->subjectId !== $b['subjectId']) {
                throw new DomainProblem('unit-subject-mismatch', 'The unit belongs to another subject');
            }
        }
        if ($b['lessonId'] !== null) {
            $lesson = $this->curriculum->lessons([$b['lessonId']])[$b['lessonId']] ?? throw new NotFoundProblem('Lesson', $b['lessonId']);
            if ($lesson->subjectId !== $b['subjectId']) {
                throw new DomainProblem('lesson-subject-mismatch', 'The lesson belongs to another subject');
            }
            if ($b['unitId'] !== null && $lesson->unitId !== $b['unitId']) {
                throw new DomainProblem('lesson-unit-mismatch', 'The lesson is not in the unit');
            }
        }
        RichDocs::validate($b['body']);
        if (count($b['fileIds']) > 20) {
            throw new DomainProblem('too-many-files', 'At most 20 attachments');
        }
        /** @var array<string, StoredFile> $stored */
        $stored = [];
        foreach (array_diff(self::distinct([...$b['fileIds'], ...RichDocs::fileIds($b['body'])]), $known) as $fid) {
            $stored[$fid] = $this->files->requireOwnReadyFile($fid, FilePurpose::Content);
        }
        $all = $this->files->infos($b['fileIds']);
        switch ($b['kind']) {
            case 'DOC':
                if ($b['body'] === null) {
                    throw new DomainProblem('body-required', 'A document needs a body');
                }
                break;
            case 'PDF':
                $ok = $b['fileIds'] !== [];
                foreach ($b['fileIds'] as $fid) {
                    $ok = $ok && (($all[$fid] ?? $stored[$fid] ?? null)?->mime === 'application/pdf');
                }
                if (! $ok) {
                    throw new DomainProblem('pdf-required', 'Attach the PDF file');
                }
                break;
            case 'FILE':
                if ($b['fileIds'] === []) {
                    throw new DomainProblem('file-required', 'Attach at least one file');
                }
                break;
            default:
                $url = $b['videoUrl'] === null ? null : trim($b['videoUrl']);
                $parts = $url === null || mb_strlen($url) > 2000 ? false : parse_url($url);
                if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || trim($parts['host'] ?? '') === '') {
                    throw new DomainProblem('invalid-video-url', 'Use an https video link');
                }
        }
    }

    /** @param array{ar: string, en: string|null} $title */
    public static function validateTitle(array $title): void
    {
        if (trim($title['ar']) === '') {
            throw new DomainProblem('title-required', 'The Arabic title is required');
        }
        if (mb_strlen($title['ar']) > 200 || mb_strlen($title['en'] ?? '') > 200) {
            throw new DomainProblem('title-too-long', 'Titles are at most 200 characters');
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function distinct(array $ids): array
    {
        return array_values(array_unique(array_map(strtolower(...), $ids)));
    }
}
