<?php

declare(strict_types=1);

use App\Modules\Assessment\Questions\ImportText;
use App\Platform\Sheets\Xlsx;
use Illuminate\Support\Facades\File;
use Tests\Support\Academic\School;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| Questions import from the Word template and from Excel (R11.4, Kotlin ExamVariantsIT third test).
*/

uses(RefreshDatabase::class);

const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @param array<string, string> $auth */
function questionUpload(array $auth, string $name, string $mime, string $bytes): string
{
    $t = test();
    $ticket = $t->postJson('/api/v1/files', ['fileName' => $name, 'mime' => $mime, 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $auth)->assertCreated();
    $t->call('PUT', $ticket->json('uploadUrl'), [], [], [], $t->transformHeadersToServerVars($auth + ['Content-Type' => $mime]), $bytes)->assertOk();

    return (string) $ticket->json('fileId');
}

/** The template with its first TaallamCorrect paragraph turned into a plain option. */
function brokenTemplate(string $docx): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, $docx);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $at = (int) strpos($xml, 'w:val="TaallamCorrect"');
    $zip->addFromString('word/document.xml', substr_replace($xml, 'w:val="TaallamOption"', $at, strlen('w:val="TaallamCorrect"')));
    $zip->close();
    $out = (string) file_get_contents($path);
    File::delete($path);

    return $out;
}

it('turns import text into rich documents, types and answers', function (): void {
    expect(ImportText::doc("ناتج \$3 \\times 4\$\n\n سطر ثانٍ "))->toBe(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'ناتج '], ['type' => 'mathInline', 'attrs' => ['latex' => '3 \\times 4']]]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'سطر ثانٍ']]],
    ]])
        ->and(ImportText::type('صح وخطأ'))->toBe('TRUE_FALSE')->and(ImportText::type('single choice'))->toBe('SINGLE_CHOICE')->and(ImportText::type('x'))->toBeNull()
        ->and(ImportText::bool('صواب'))->toBeTrue()->and(ImportText::bool('خطا'))->toBeFalse()
        ->and(ImportText::numeric('١٢٫٥ ± 0.1 سم'))->toBe(['value' => 12.5, 'tolerance' => 0.1, 'unit' => 'سم'])
        ->and(ImportText::numeric('4'))->toBe(['value' => 4, 'tolerance' => 0, 'unit' => null])
        ->and(ImportText::decimal('٢,٥'))->toBe('2.5')->and(ImportText::decimal('abc'))->toBeNull();
});

it('imports questions from the Word template and from Excel', function (): void {
    $tenant = Provisioning::provision('exv-gamma', '+201000009103');
    $auth = ['Authorization' => 'Bearer '.Provisioning::otpToken($tenant->id, 'exv-gamma', '+201000009103', $this->otp)];
    $s = School::setup($auth, gradeCodes: ['G1'], subjectCodes: ['MATH']);
    $math = $s->subjects['MATH'];

    // The template itself is a valid file with four example questions.
    $res = $this->get('/api/v1/questions/import/word-template', $auth)->assertOk()->assertHeader('Content-Type', DOCX);
    $template = (string) $res->getContent();
    $fileId = questionUpload($auth, 'questions.docx', DOCX, $template);
    $dry = $this->postJson('/api/v1/questions/import/word', ['fileId' => $fileId, 'subjectId' => $math], $auth)->assertOk();
    expect($dry->json('questions'))->toBe(4)->and($dry->json('problems'))->toBe([])->and($dry->json('committed'))->toBeFalse();
    $done = $this->postJson('/api/v1/questions/import/word', ['fileId' => $fileId, 'subjectId' => $math, 'commit' => true], $auth)->assertOk();
    expect($done->json('createdIds'))->toHaveCount(4);
    $first = $this->getJson('/api/v1/questions/'.$done->json('createdIds.0'), $auth)->assertOk();
    expect($first->json('type'))->toBe('SINGLE_CHOICE')->and($first->json('source'))->toBe('IMPORT')
        ->and(json_encode($first->json('stem')))->toContain('mathInline')->toContain('\\\\frac{1}{2}')
        ->and($first->json('options.0.correct'))->toBeTrue();
    $essay = $this->getJson('/api/v1/questions/'.$done->json('createdIds.3'), $auth)->assertOk();
    expect($essay->json('rubric.criteria'))->toHaveCount(2)->and($essay->json('defaultMarks'))->toEqual(4);

    // A broken file reports every problem and saves nothing.
    $brokenId = questionUpload($auth, 'broken.docx', DOCX, brokenTemplate($template));
    $report = $this->postJson('/api/v1/questions/import/word', ['fileId' => $brokenId, 'subjectId' => $math, 'commit' => true], $auth)->assertOk();
    expect($report->json('committed'))->toBeFalse()->and(array_column($report->json('problems'), 'question'))->toBe([1]);
    // Only .docx files.
    $csv = questionUpload($auth, 'q.csv', 'text/csv', "a,b\n");
    $this->postJson('/api/v1/questions/import/word', ['fileId' => $csv, 'subjectId' => $math], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-file');

    // Excel: one row per question, with an invalid row reported.
    $headers = ['subjectCode', 'type', 'stem', 'optionA', 'optionB', 'optionC', 'correct', 'answer', 'marks', 'difficulty'];
    $rows = [
        ['MATH', 'SINGLE_CHOICE', 'ناتج $3 \\times 4$', '12', '7', '34', 'أ', null, '1', '2'],
        ['MATH', 'صح وخطأ', 'الصفر عدد زوجي', null, null, null, null, 'صح', '1', '1'],
        ['MATH', 'NUMERIC', 'نصف العدد ٩', null, null, null, null, '4.5 ± 0.01', '2', '3'],
        ['MATH', 'SINGLE_CHOICE', 'سؤال بلا إجابة صحيحة', '1', '2', null, null, null, '1', '2'],
    ];
    $cells = static fn (array $r): array => array_map(static fn (?string $v): array => ['value' => $v], $r);
    $xlsx = Xlsx::write([['name' => 'الأسئلة', 'rtl' => true, 'widths' => [], 'rows' => [$cells($headers), ...array_map($cells, $rows)]]]);
    $xlsxId = questionUpload($auth, 'questions.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $xlsx);
    $run = (string) $this->postJson('/api/v1/imports', ['entity' => 'QUESTIONS', 'fileId' => $xlsxId, 'dryRun' => true], $auth)->assertStatus(202)->json('id');
    $commit = (string) $this->postJson("/api/v1/imports/{$run}/commit", ['skipInvalidRows' => true], $auth)->assertStatus(202)->json('id');
    $xlsxReport = $this->getJson("/api/v1/imports/{$commit}/report", $auth)->assertOk();
    expect($xlsxReport->getContent())->toContain('options');
    $imported = array_values(array_filter($this->getJson("/api/v1/questions?subjectId={$math}&limit=200", $auth)->assertOk()->json('items'), static fn (array $q): bool => $q['source'] === 'IMPORT'));
    expect($imported)->toHaveCount(4 + 3);
    $find = static fn (string $type, string $needle): array => array_values(array_filter($imported, static fn (array $q): bool => $q['type'] === $type && str_contains((string) json_encode($q['stem'], JSON_UNESCAPED_UNICODE), $needle)))[0];
    expect($find('NUMERIC', 'نصف')['answerSpec']['value'])->toBe(4.5)
        ->and($find('TRUE_FALSE', 'الصفر')['answerSpec']['value'])->toBeTrue()
        ->and($find('SINGLE_CHOICE', 'times')['options'][0]['correct'])->toBeTrue();
    // The import engine offers a template for the entity.
    $this->get('/api/v1/imports/templates/QUESTIONS?locale=ar', $auth)->assertOk();
});
