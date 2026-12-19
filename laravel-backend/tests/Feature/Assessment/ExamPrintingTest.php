<?php

declare(strict_types=1);

use App\Modules\Assessment\Printing\SheetSigner;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Qr\QrImage;
use Illuminate\Support\Facades\File;
use Tests\Support\Assessment\ExamFixture;
use Tests\Support\Assessment\ExamSchool;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Exam printing (R13, Kotlin ExamPdfIT). There is no PDF engine in the test environment: the fake engine records the
| HTML it is given, so the tests read the printed text there. What only a real browser shows (page breaks, page numbers,
| typeset equations, pixel positions of the corner marks) is not checked here.
*/

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/**
 * Prints and returns the stored file's bytes.
 *
 * @param  array<string, string>  $auth
 * @param  array<string, mixed>  $body
 */
function printExam(array $auth, string $examId, array $body): string
{
    $t = test();
    $job = $t->postJson("/api/v1/exams/{$examId}/print", $body, $auth)->assertStatus(202);
    $done = $t->getJson('/api/v1/jobs/'.$job->json('id'), $auth)->assertOk();
    expect($done->json('status'))->toBe('SUCCEEDED');
    $link = (string) $t->getJson('/api/v1/files/'.$done->json('resultFileId'), $auth)->assertOk()->json('downloadUrl');

    return (string) $t->get($link)->assertOk()->streamedContent();
}

/** Visible text of printed HTML: tags and the style and script blocks removed, whitespace collapsed. */
function printedText(string $html): string
{
    $html = (string) preg_replace('#<(style|script)\b[^>]*>.*?</\1>#s', ' ', $html);

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
}

it('prints the paper per variant, the answer keys and the rubric', function (): void {
    $c = ExamSchool::setup('pdf-alpha', 9201, $this->otp, students: 6);
    $exam = ExamFixture::build($c);
    $this->postJson("/api/v1/exams/{$exam['id']}/print", ['document' => 'EXAM'], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'renderer-unavailable');
    $fake = FakePdfEngine::install();

    $pdf = printExam($c['teacherAuth'], $exam['id'], ['document' => 'EXAM', 'variants' => ['A']]);
    expect($pdf)->toStartWith('%PDF');
    $html = $fake->printed[0];
    $text = printedText($html);
    expect($text)->toContain('امتحان الرياضيات')->toContain('السؤال الأول: اختر الإجابة الصحيحة')->toContain('أجب عن جميع الأسئلة')
        ->toContain('النموذج A')->toContain('الدرجة الكلية: 29 درجة')->toContain('انتهت الأسئلة');
    // Every question once, in variant A's (the author's) order; equations are left for KaTeX; page numbers are in the page CSS.
    $positions = array_map(static fn (int $n): int => (int) mb_strpos($text, "Q{$n}S"), range(1, 20));
    expect($positions)->toBe(array_values(array_unique($positions)))->and($positions)->toEqual(collect($positions)->sort()->values()->all())
        ->and($html)->toContain('data-latex="\\frac{1}{2} + \\frac{1}{3}"')->toContain('counter(page)')->not->toContain('مسودة');
    // "لا شيء مما سبق" keeps the fourth place (د) on the author's variant.
    expect($text)->toContain('د) Q1E لا شيء مما سبق');

    // Answer key per variant and the rubric of the essay question.
    printExam($c['teacherAuth'], $exam['id'], ['document' => 'ANSWER_KEY']);
    $key = printedText($fake->printed[1]);
    expect($key)->toContain('نموذج الإجابة')->toContain('صح')->toContain('انظر سلّم التقدير')->toContain('1 ← ');
    preg_match_all('/النموذج ([ABC])/u', $key, $m);
    expect(array_values(array_unique($m[1])))->toEqualCanonicalizing(['A', 'B', 'C']);
    printExam($c['teacherAuth'], $exam['id'], ['document' => 'RUBRIC']);
    expect(printedText($fake->printed[2]))->toContain('توحيد المقامات')->toContain('سلّم التقدير');
    $this->postJson("/api/v1/exams/{$exam['id']}/print", ['document' => 'EXAM', 'variants' => ['Z']], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'invalid-variant');
});

it('prints bubble sheets with a signed QR, seating plans, hall lists and Word papers', function (): void {
    $c = ExamSchool::setup('pdf-beta', 9202, $this->otp, students: 7);
    $exam = ExamFixture::build($c);
    $examId = $exam['id'];
    $fake = FakePdfEngine::install();
    $rooms = array_map(fn (int $i): string => (string) $this->postJson('/api/v1/rooms', [
        'branchId' => $c['s']->branchId, 'code' => "H{$i}", 'name' => ['ar' => "لجنة {$i}"], 'kind' => 'CLASSROOM', 'capacity' => 4,
    ], $c['ownerAuth'])->assertCreated()->json('id'), [1, 2]);
    $request = ['classIds' => [$c['s']->classes['G1-A'], $c['s']->classes['G1-B']], 'roomIds' => $rooms, 'mixClasses' => true];

    $plan = $this->postJson("/api/v1/exams/{$examId}/seating", [...$request, 'document' => 'SEATING_PLAN'], $c['teacherAuth'])->assertOk()->json();
    $seats = array_merge(...array_column($plan['rooms'], 'seats'));
    expect($seats)->toHaveCount(7)->and($plan['rooms'][0]['seats'])->toHaveCount(4)
        // Neighbours sit different variants, and classmates alternate.
        ->and(array_slice(array_column($seats, 'variant'), 0, 4))->toBe(['A', 'B', 'C', 'A'])
        ->and(array_unique(array_column(array_slice($seats, 0, 2), 'classId')))->toHaveCount(2);
    $this->postJson("/api/v1/exams/{$examId}/seating", [...$request, 'roomIds' => [$rooms[0]], 'document' => 'SEATING_PLAN'], $c['teacherAuth'])
        ->assertStatus(422)->assertJsonPath('code', 'not-enough-seats');

    // Bubble sheets: one per seated student, with a QR naming exam, variant and student.
    printExam($c['teacherAuth'], $examId, [...$request, 'document' => 'BUBBLE_SHEETS']);
    $sheets = $fake->printed[0];
    expect(substr_count($sheets, '<div class="sheet">'))->toBe(7)->and(substr_count($sheets, 'class="mark '))->toBe(28)->and(printedText($sheets))->toContain('النموذج A');
    preg_match('#<img class="qr" src="data:image/png;base64,([^"]+)"#', $sheets, $qr);
    expect($qr)->not->toBe([]);
    $signer = resolve(SheetSigner::class);
    $payload = $signer->sign($c['tenantId'], $examId, 'A', $seats[0]['studentId']);
    // The image is the QR of the signed payload naming the first seat.
    expect(base64_decode($qr[1]))->toBe(QrImage::png($payload, margin: 4, modulePx: 8))
        ->and($signer->verify($payload))->toBe(['t' => $c['tenantId'], 'e' => $examId, 'v' => 'A', 's' => $seats[0]['studentId']]);
    $forged = explode('.', $payload);
    $forged[1] = rtrim(strtr(base64_encode((string) json_encode(['t' => $c['tenantId'], 'e' => $examId, 'v' => 'B', 's' => null])), '+/', '-_'), '=');
    expect(fn () => $signer->verify(implode('.', $forged)))->toThrow(DomainProblem::class);

    printExam($c['teacherAuth'], $examId, [...$request, 'document' => 'HALL_LIST']);
    expect(printedText($fake->printed[1]))->toContain('كشف اللجنة')->toContain('لجنة 1')->toContain('لجنة 2')->toContain('التوقيع');
    printExam($c['teacherAuth'], $examId, [...$request, 'document' => 'SEATING_PLAN']);
    expect(printedText($fake->printed[2]))->toContain('خريطة الجلوس')->and($fake->printed[2])->toContain('landscape');

    // Word: the exam paper per variant, right-to-left.
    $docx = printExam($c['teacherAuth'], $examId, ['document' => 'EXAM', 'format' => 'DOCX', 'variants' => ['B']]);
    $path = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, $docx);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    File::delete($path);
    $text = html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)));
    expect($text)->toContain('امتحان الرياضيات')->toContain('النموذج B')->toContain('\\(x\\)')
        ->and(substr($xml, (int) strpos($xml, '<w:p>'), 40))->toContain('<w:bidi/>');
    $this->postJson("/api/v1/exams/{$examId}/print", ['document' => 'BUBBLE_SHEETS', 'format' => 'DOCX'], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'format-unsupported');
});

it('lets only the department print drafts, and nobody of another tenant', function (): void {
    $c = ExamSchool::setup('pdf-gamma', 9203, $this->otp);
    $exam = ExamFixture::build($c, approve: false);
    $fake = FakePdfEngine::install();
    $this->postJson("/api/v1/exams/{$exam['id']}/print", ['document' => 'EXAM'], $c['teacherAuth'])->assertStatus(422)->assertJsonPath('code', 'print-not-allowed');
    printExam($c['ownerAuth'], $exam['id'], ['document' => 'EXAM', 'variants' => ['A']]);
    expect($fake->printed[0])->toContain('مسودة');

    $other = Provisioning::provision('pdf-delta', '+201000009204');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($other->id, 'pdf-delta', '+201000009204', $this->otp)];
    $this->postJson("/api/v1/exams/{$exam['id']}/print", ['document' => 'EXAM'], $auth)->assertNotFound();
});
