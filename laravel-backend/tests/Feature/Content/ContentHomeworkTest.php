<?php

declare(strict_types=1);

use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| AT-5.2 (Kotlin ContentHomeworkIT): a teacher publishes a lesson with an equation and an image to two classes; students
| there see the published version (not later drafts) and can fetch the offline package; a third class cannot. Sharing to
| view or copy, homework with files, resubmission rules, the late penalty and grading.
*/

uses(RefreshDatabase::class);

const CONTENT_PNG = "\x89PNG\r\n\x1a\n".'0123456789abcdefghijklmnopqrstuvwxyz0123456789abcdefghijklmnopqrstu';

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
    $this->filesRoot = sys_get_temp_dir().'/taallam-files-'.bin2hex(random_bytes(6));
    config(['taallam.files.root' => $this->filesRoot]);
});

afterEach(function (): void {
    File::deleteDirectory($this->filesRoot);
});

/**
 * Teacher 1 teaches MATH in G1-A and G1-B, teacher 2 in G1-C; one student per class with their own login, and the
 * mother of the G1-A student.
 *
 * @return array{s: School, teacher: string, teacherAuth: array<string, string>, otherTeacher: string, otherAuth: array<string, string>, students: array<string, string>, studentAuth: array<string, array<string, string>>, parentAuth: array<string, string>, assignmentA: string}
 */
function contentSchool(string $code, int $base, CapturingOtpSender $otp): array
{
    $t = test();
    $tenant = Provisioning::provision($code, "+20100000{$base}");
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, "+20100000{$base}", $otp)];
    $today = AttendanceClass::today();
    $s = School::setup($auth, $today->subDays(30)->toDateString(), $today->addDays(300)->toDateString(), ['G1'], ['MATH']);
    $assignments = [];
    $teacher = static function (string $name, string $phone, array $classes) use ($t, $s, $auth, $today, $tenant, $code, $otp, &$assignments): array {
        $id = AttendanceClass::staff($s, $name, $phone, true);
        foreach ($classes as $c) {
            $assignments[$c] = (string) $t->postJson('/api/v1/teaching-assignments', [
                'academicYearId' => $s->yearId, 'teacherId' => $id, 'subjectId' => $s->subjects['MATH'], 'classSectionId' => $s->classes[$c],
                'validFrom' => $today->subDays(30)->toDateString(),
            ], $auth)->assertCreated()->json('id');
        }

        return [$id, AttendanceClass::teacherAuth($s, $tenant->id, $code, $id, $phone, $otp)];
    };
    [$t1, $t1Auth] = $teacher('المعلمة هدى', "+2010{$base}0009", ['G1-A', 'G1-B']);
    [$t2, $t2Auth] = $teacher('المعلم كريم', "+2010{$base}0008", ['G1-C']);
    $studentRole = collect($t->getJson('/api/v1/roles', $auth)->assertOk()->json())->firstWhere('key', 'student')['id'];
    $students = [];
    $tokens = [];
    foreach (['G1-A', 'G1-B', 'G1-C'] as $i => $c) {
        $id = People::createStudent($s, "طالب {$c}");
        People::enroll($s, $id, $c, $today->subDays(30)->toDateString());
        $phone = "+2010{$base}00".($i + 1).'1';
        $t->postJson('/api/v1/users', [
            'displayName' => "طالب {$c}", 'phone' => $phone, 'personType' => 'STUDENT', 'personId' => $id,
            'roles' => [['roleId' => $studentRole, 'scopeType' => 'SELF', 'scopeId' => $id]],
        ], $auth)->assertCreated();
        $students[$c] = $id;
        $tokens[$c] = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $phone, $otp)];
    }
    $parentPhone = "+2010{$base}0077";
    $t->postJson("/api/v1/students/{$students['G1-A']}/guardians", [
        'guardian' => ['fullName' => ['ar' => 'ولي أمر'], 'phone' => $parentPhone], 'relation' => 'MOTHER', 'isPrimary' => true,
    ], $auth)->assertCreated();

    return [
        's' => $s, 'teacher' => $t1, 'teacherAuth' => $t1Auth, 'otherTeacher' => $t2, 'otherAuth' => $t2Auth, 'students' => $students, 'studentAuth' => $tokens,
        'parentAuth' => ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, $code, $parentPhone, $otp)], 'assignmentA' => $assignments['G1-A'],
    ];
}

/** @return array<string, mixed> */
function lessonDoc(string $latex, ?string $imageId = null): array
{
    $content = [
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'نظرية فيثاغورس']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'المعادلة: '], ['type' => 'mathInline', 'attrs' => ['latex' => $latex]]]],
    ];
    if ($imageId !== null) {
        $content[] = ['type' => 'image', 'attrs' => ['fileId' => $imageId, 'alt' => 'مثلث']];
    }

    return ['type' => 'doc', 'content' => $content];
}

/** @param array<string, string> $auth */
function contentUpload(array $auth, string $name, string $purpose): string
{
    $ticket = test()->postJson('/api/v1/files', ['fileName' => $name, 'mime' => 'image/png', 'size' => strlen(CONTENT_PNG), 'purpose' => $purpose], $auth)->assertCreated();
    test()->call('PUT', $ticket->json('uploadUrl'), [], [], [], test()->transformHeadersToServerVars($auth + ['Content-Type' => 'image/png']), CONTENT_PNG)->assertOk();

    return (string) $ticket->json('fileId');
}

/**
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function setHomework(array $c, array $extra = []): array
{
    return test()->postJson('/api/v1/homework', [
        'teachingAssignmentId' => $c['assignmentA'], 'title' => ['ar' => 'تمارين صفحة ١٢'], 'dueAt' => CarbonImmutable::now('UTC')->addDays(3)->toIso8601ZuluString(),
        'maxMarks' => 10, 'latePolicy' => 'ACCEPT_WITH_PENALTY', 'latePenaltyPctPerDay' => 10, ...$extra,
    ], $c['teacherAuth'])->assertCreated()->json();
}

it('publishes a lesson to two classes with its equation and serves it offline', function (): void {
    $c = contentSchool('cnt-alpha', 8201, $this->otp);
    $math = $c['s']->subjects['MATH'];
    $image = contentUpload($c['teacherAuth'], 'triangle.png', 'CONTENT');
    $created = $this->postJson('/api/v1/content', [
        'title' => ['ar' => 'فيثاغورس', 'en' => 'Pythagoras'], 'kind' => 'DOC', 'subjectId' => $math, 'body' => lessonDoc('a^2+b^2=c^2', $image),
    ], $c['teacherAuth'])->assertCreated();
    $id = $created->json('id');
    expect($created->json('currentVersion'))->toBe(1)->and($created->json('publishedVersion'))->toBeNull();

    // Before publishing, students see nothing; the teacher cannot publish to a class they do not teach.
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-A'])->assertNotFound();
    $this->postJson("/api/v1/content/{$id}/publish", ['classIds' => [$c['s']->classes['G1-C']]], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'class-not-taught');

    $published = $this->postJson("/api/v1/content/{$id}/publish", ['classIds' => [$c['s']->classes['G1-A'], $c['s']->classes['G1-B']]], $c['teacherAuth'])->assertOk();
    expect($published->json('publishedVersion'))->toBe(1)
        ->and($published->json('publishedTo'))->toEqualCanonicalizing([$c['s']->classes['G1-A'], $c['s']->classes['G1-B']]);
    expect(DB::table('platform_outbox_event')->where('event_type', 'content.published')->count())->toBe(1);

    foreach (['G1-A', 'G1-B'] as $cls) {
        $list = $this->getJson("/api/v1/content?subjectId={$math}", $c['studentAuth'][$cls])->assertOk()->json('items');
        expect(array_column($list, 'id'))->toBe([$id]);
        $seen = $this->getJson("/api/v1/content/{$id}", $c['studentAuth'][$cls])->assertOk();
        expect(json_encode($seen->json('body')))->toContain('a^2+b^2=c^2')->and($seen->json('canEdit'))->toBeFalse();
    }
    // Each student's first view is recorded once, with its event.
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-A'])->assertOk();
    expect(DB::table('content_content_view')->where('content_id', $id)->count())->toBe(2)
        ->and(DB::table('platform_outbox_event')->where('event_type', 'content.viewed')->count())->toBe(2);
    expect($this->getJson('/api/v1/content', $c['studentAuth']['G1-C'])->assertOk()->json('items'))->toBe([]);
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-C'])->assertNotFound();
    // The parent of the G1-A student reads it too.
    $this->getJson("/api/v1/content/{$id}", $c['parentAuth'])->assertOk()->assertJsonPath('title.ar', 'فيثاغورس');

    // A later draft stays private until it is published again.
    $this->putJson("/api/v1/content/{$id}", ['title' => ['ar' => 'فيثاغورس ٢'], 'kind' => 'DOC', 'subjectId' => $math, 'body' => lessonDoc('c=\\sqrt{a^2+b^2}', $image)],
        [...$c['teacherAuth'], 'If-Match' => '"'.$published->json('version').'"'])->assertOk();
    $stillV1 = $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-A'])->assertOk();
    expect($stillV1->json('title.ar'))->toBe('فيثاغورس')->and($stillV1->json('shownVersion'))->toBe(1);

    // Offline package: the published body plus a signed, checksummed image link that downloads.
    $pkg = $this->getJson("/api/v1/content/{$id}/offline-package", $c['studentAuth']['G1-A'])->assertOk();
    expect($pkg->json('version'))->toBe(1)->and(json_encode($pkg->json('body')))->toContain('a^2+b^2=c^2');
    $asset = $pkg->json('assets.0');
    expect($pkg->json('assets'))->toHaveCount(1)->and($asset['fileId'])->toBe($image);
    $bytes = $this->get($asset['url'], $c['studentAuth']['G1-A'])->assertOk()->streamedContent();
    expect(hash('sha256', $bytes))->toBe($asset['sha256']);

    $v2 = $this->postJson("/api/v1/content/{$id}/publish", ['classIds' => [$c['s']->classes['G1-A']]], $c['teacherAuth'])->assertOk();
    expect($v2->json('publishedVersion'))->toBe(2);
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-A'])->assertOk()->assertJsonPath('title.ar', 'فيثاغورس ٢');
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-B'])->assertNotFound();
    // The first version stays readable for the owner, unchanged.
    expect(json_encode($this->getJson("/api/v1/content/{$id}?version=1", $c['teacherAuth'])->assertOk()->json('body')))->toContain('a^2+b^2=c^2');

    // Sharing: view first (no edit, no copy), then copy.
    $this->getJson("/api/v1/content/{$id}", $c['otherAuth'])->assertNotFound();
    $this->postJson("/api/v1/content/{$id}/shares", ['teacherId' => $c['otherTeacher'], 'mode' => 'VIEW'], $c['teacherAuth'])->assertNoContent();
    $this->getJson("/api/v1/content/{$id}", $c['otherAuth'])->assertOk()->assertJsonPath('canEdit', false);
    $this->putJson("/api/v1/content/{$id}", ['title' => ['ar' => 'x'], 'kind' => 'DOC', 'subjectId' => $math, 'body' => lessonDoc('x')], $c['otherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'content-read-only');
    $this->postJson("/api/v1/content/{$id}/copy", [], $c['otherAuth'])->assertStatus(422)->assertJsonPath('code', 'copy-not-allowed');
    $this->postJson("/api/v1/content/{$id}/shares", ['teacherId' => $c['otherTeacher'], 'mode' => 'COPY'], $c['teacherAuth'])->assertNoContent();
    $copy = $this->postJson("/api/v1/content/{$id}/copy", [], $c['otherAuth'])->assertCreated();
    expect($copy->json('ownerTeacherId'))->toBe($c['otherTeacher'])->and($copy->json('canEdit'))->toBeTrue();
    // The copy keeps the image; the new owner can publish it to their own class.
    $copied = $this->postJson("/api/v1/content/{$copy->json('id')}/publish", ['classIds' => [$c['s']->classes['G1-C']]], $c['otherAuth'])->assertOk();
    expect($copied->json('publishedVersion'))->toBe(1)
        ->and($this->getJson("/api/v1/content/{$copy->json('id')}/offline-package", $c['studentAuth']['G1-C'])->assertOk()->json('assets'))->toHaveCount(1);

    // Search by title, Arabic-normalised.
    expect(array_column($this->getJson('/api/v1/content?q='.urlencode('فيثاغورس'), $c['teacherAuth'])->assertOk()->json('items'), 'id'))->toBe([$id]);

    // Unsafe documents are refused.
    $this->postJson('/api/v1/content', [
        'title' => ['ar' => 'رابط'], 'kind' => 'DOC', 'subjectId' => $math,
        'body' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]]]]]],
    ], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'invalid-document');
    $this->postJson('/api/v1/content', ['title' => ['ar' => 'فيديو'], 'kind' => 'VIDEO_LINK', 'subjectId' => $math, 'videoUrl' => 'http://example.com/v'], $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid-video-url');

    // Unpublishing hides it from students again; deleting removes it.
    $this->deleteJson("/api/v1/content/{$id}/publish", [], $c['teacherAuth'])->assertNoContent();
    $this->getJson("/api/v1/content/{$id}", $c['studentAuth']['G1-A'])->assertNotFound();
    $this->deleteJson("/api/v1/content/{$id}", [], $c['teacherAuth'])->assertNoContent();
    $this->getJson("/api/v1/content/{$id}", $c['teacherAuth'])->assertNotFound();
});

it('takes homework submissions with resubmission rules, the late penalty and grading', function (): void {
    $c = contentSchool('cnt-beta', 8202, $this->otp);
    $hw = setHomework($c);
    $hwId = $hw['id'];
    expect($hw['status'])->toBe('OPEN')->and($hw['submittedCount'])->toBe(0);
    expect(DB::table('platform_outbox_event')->where('event_type', 'homework.assigned')->count())->toBe(1);

    // The G1-A student sees it as not submitted; the G1-B student does not see it.
    $mine = $this->getJson('/api/v1/homework', $c['studentAuth']['G1-A'])->assertOk()->json('items');
    expect($mine)->toHaveCount(1)->and($mine[0]['mySubmissionStatus'])->toBe('NOT_SUBMITTED')->and($mine[0]['targetStudentIds'])->toBeNull();
    expect($this->getJson('/api/v1/homework', $c['studentAuth']['G1-B'])->assertOk()->json('items'))->toBe([]);
    $this->postJson("/api/v1/homework/{$hwId}/submissions", ['text' => 'x'], $c['studentAuth']['G1-B'])->assertNotFound();

    // Empty submissions are refused; a photo of the answer is accepted.
    $this->postJson("/api/v1/homework/{$hwId}/submissions", ['text' => '  '], $c['studentAuth']['G1-A'])->assertStatus(422)->assertJsonPath('code', 'submission-empty');
    $photo = contentUpload($c['studentAuth']['G1-A'], 'answer.png', 'SUBMISSION');
    $sub = $this->postJson("/api/v1/homework/{$hwId}/submissions", ['text' => 'الحل مرفق', 'fileIds' => [$photo]], [...$c['studentAuth']['G1-A'], 'Idempotency-Key' => 'sub-1'])
        ->assertCreated();
    expect($sub->json('late'))->toBeFalse();
    // A lost response retried with the same key returns the same submission; a new attempt is refused.
    expect($this->postJson("/api/v1/homework/{$hwId}/submissions", ['text' => 'الحل مرفق', 'fileIds' => [$photo]], [...$c['studentAuth']['G1-A'], 'Idempotency-Key' => 'sub-1'])
        ->assertCreated()->json('id'))->toBe($sub->json('id'));
    $this->postJson("/api/v1/homework/{$hwId}/submissions", ['text' => 'مرة أخرى'], $c['studentAuth']['G1-A'])->assertStatus(409)->assertJsonPath('code', 'already-submitted');

    // The teacher sees the submission with its photo, which they can download; the other teacher cannot.
    $subs = $this->getJson("/api/v1/homework/{$hwId}/submissions", $c['teacherAuth'])->assertOk()->json();
    expect($subs)->toHaveCount(1)->and($subs[0]['studentName']['ar'])->toBe('طالب G1-A');
    $this->get($subs[0]['attachments'][0]['url'], $c['teacherAuth'])->assertOk();
    $this->getJson("/api/v1/files/{$photo}", $c['otherAuth'])->assertNotFound();
    $this->getJson("/api/v1/files/{$photo}", $c['teacherAuth'])->assertOk();
    $this->getJson("/api/v1/homework/{$hwId}", $c['teacherAuth'])->assertOk()->assertJsonPath('submittedCount', 1);

    $this->postJson("/api/v1/submissions/{$sub->json('id')}/grade", ['marks' => 11], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'marks-out-of-range');
    $graded = $this->postJson("/api/v1/submissions/{$sub->json('id')}/grade", [
        'marks' => 8.5, 'feedback' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'أحسنت']]]]],
    ], $c['teacherAuth'])->assertOk();
    expect($graded->json('marks'))->toEqual(8.5)->and($graded->json('penaltyApplied'))->toEqual(0);
    expect($this->getJson('/api/v1/homework', $c['parentAuth'])->assertOk()->json('items.0.mySubmissionStatus'))->toBe('GRADED');
    expect(DB::table('platform_outbox_event')->where('event_type', 'homework.graded')->count())->toBe(1);
    // Another teacher cannot grade it.
    $this->postJson("/api/v1/submissions/{$sub->json('id')}/grade", ['marks' => 1], $c['otherAuth'])->assertNotFound();

    // Late work: the due time moves 36 hours into the past (2 started days × 10% = 20%); parents may view but not submit.
    $late = setHomework($c, ['title' => ['ar' => 'واجب متأخر'], 'allowResubmit' => true]);
    $this->putJson("/api/v1/homework/{$late['id']}", [
        'teachingAssignmentId' => $c['assignmentA'], 'title' => ['ar' => 'واجب متأخر'], 'dueAt' => CarbonImmutable::now('UTC')->subHours(36)->toIso8601ZuluString(),
        'maxMarks' => 10, 'latePolicy' => 'ACCEPT_WITH_PENALTY', 'latePenaltyPctPerDay' => 10, 'allowResubmit' => true,
    ], [...$c['teacherAuth'], 'If-Match' => '"'.$late['version'].'"'])->assertOk()->assertJsonPath('status', 'OVERDUE');
    $this->postJson("/api/v1/homework/{$late['id']}/submissions", ['text' => 'الحل'], $c['parentAuth'])->assertForbidden();
    $lateSub = $this->postJson("/api/v1/homework/{$late['id']}/submissions", ['text' => 'الحل'], $c['studentAuth']['G1-A'])->assertCreated();
    expect($lateSub->json('late'))->toBeTrue();
    // Resubmission closes at the due time even when allowed.
    $this->postJson("/api/v1/homework/{$late['id']}/submissions", ['text' => 'تعديل'], $c['studentAuth']['G1-A'])->assertStatus(409)->assertJsonPath('code', 'resubmit-closed');
    $lateGraded = $this->postJson("/api/v1/submissions/{$lateSub->json('id')}/grade", ['marks' => 10], $c['teacherAuth'])->assertOk();
    expect($lateGraded->json('rawMarks'))->toEqual(10)->and($lateGraded->json('marks'))->toEqual(8)->and($lateGraded->json('penaltyApplied'))->toEqual(2);

    // REJECT closes submissions at the due time; a return for revision reopens it for that student.
    $strict = setHomework($c, ['title' => ['ar' => 'واجب صارم'], 'latePolicy' => 'REJECT']);
    $strictSub = $this->postJson("/api/v1/homework/{$strict['id']}/submissions", ['text' => 'إجابة'], $c['studentAuth']['G1-A'])->assertCreated();
    $this->putJson("/api/v1/homework/{$strict['id']}", [
        'teachingAssignmentId' => $c['assignmentA'], 'title' => ['ar' => 'واجب صارم'], 'dueAt' => CarbonImmutable::now('UTC')->subHour()->toIso8601ZuluString(),
        'maxMarks' => 10, 'latePolicy' => 'REJECT',
    ], $c['teacherAuth'])->assertOk();
    $this->getJson("/api/v1/homework/{$strict['id']}", $c['teacherAuth'])->assertOk()->assertJsonPath('status', 'CLOSED');
    $this->postJson("/api/v1/submissions/{$strictSub->json('id')}/grade", ['returnForRevision' => true], $c['teacherAuth'])->assertOk()->assertJsonPath('status', 'RETURNED');
    $redo = $this->postJson("/api/v1/homework/{$strict['id']}/submissions", ['text' => 'إجابة مصححة'], $c['studentAuth']['G1-A'])->assertCreated();
    expect($redo->json('attempt'))->toBe(2)->and($redo->json('status'))->toBe('SUBMITTED');

    // Graded homework cannot be deleted; homework in the past cannot be set.
    $this->deleteJson("/api/v1/homework/{$hwId}", [], $c['teacherAuth'])->assertStatus(409)->assertJsonPath('code', 'homework-graded');
    $this->postJson('/api/v1/homework', [
        'teachingAssignmentId' => $c['assignmentA'], 'title' => ['ar' => 'قديم'], 'dueAt' => CarbonImmutable::now('UTC')->subDay()->toIso8601ZuluString(),
    ], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'due-in-past');
    // The other teacher does not see the homework at all.
    $this->getJson("/api/v1/homework/{$hwId}", $c['otherAuth'])->assertNotFound();
    expect($this->getJson('/api/v1/homework', $c['otherAuth'])->assertOk()->json('items'))->toBe([]);
});

it('tells students and guardians about new homework, marks and published lessons, once each', function (): void {
    $c = contentSchool('cnt-gamma', 8203, $this->otp);
    $drain = static function (): void {
        while (resolve(OutboxRelay::class)->relayOnce() > 0) {
            // until the outbox is drained
        }
    };
    $hw = setHomework($c);
    $sub = $this->postJson("/api/v1/homework/{$hw['id']}/submissions", ['text' => 'الحل'], $c['studentAuth']['G1-A'])->assertCreated()->json();
    $this->postJson("/api/v1/submissions/{$sub['id']}/grade", ['marks' => 7.5], $c['teacherAuth'])->assertOk();
    $item = $this->postJson('/api/v1/content', ['title' => ['ar' => 'الكسور'], 'kind' => 'DOC', 'subjectId' => $c['s']->subjects['MATH'], 'body' => lessonDoc('\\frac{1}{2}')],
        $c['teacherAuth'])->assertCreated()->json();
    $this->postJson("/api/v1/content/{$item['id']}/publish", ['classIds' => [$c['s']->classes['G1-A']]], $c['teacherAuth'])->assertOk();
    $drain();
    $drain();

    $student = collect($this->getJson('/api/v1/notifications', $c['studentAuth']['G1-A'])->assertOk()->json('items'))->keyBy('eventKey');
    expect($student->keys()->sort()->values()->all())->toBe(['content.homework-assigned', 'content.homework-graded', 'content.published'])
        ->and($student['content.homework-assigned']['title'].$student['content.homework-assigned']['body'])->toContain('تمارين صفحة ١٢')
        ->and($student['content.homework-graded']['body'])->toContain('7.5')->toContain('10')
        ->and($student['content.published']['body'])->toContain('الكسور')
        ->and($student['content.published']['deepLink'])->toBe("/library/{$item['id']}");
    // The mother hears about the homework and the mark, not the lesson; the G1-B student hears nothing.
    $parent = collect($this->getJson('/api/v1/notifications', $c['parentAuth'])->assertOk()->json('items'))->pluck('eventKey')->sort()->values()->all();
    expect($parent)->toBe(['content.homework-assigned', 'content.homework-graded'])
        ->and($this->getJson('/api/v1/notifications', $c['studentAuth']['G1-B'])->assertOk()->json('items'))->toBe([]);
});
