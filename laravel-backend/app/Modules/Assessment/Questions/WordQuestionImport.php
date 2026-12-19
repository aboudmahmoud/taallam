<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Questions;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\Api\SyllabusCodes;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Tenancy\TenantDB;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Word import (R11.4, Kotlin `WordQuestionImport`): a document made from the template, where paragraph styles mark the
 * parts of each question — TaallamQuestion (starts a question; following plain paragraphs continue the text),
 * TaallamMeta ("type: …; marks: …"), TaallamOption / TaallamCorrect (choices), TaallamAnswer (answers of other types,
 * one per paragraph). `$…$` is an equation. Validation reports every problem before anything is saved; committing saves
 * all or nothing. The .docx is read and written with ZipArchive and DOM (no Office library).
 *
 * @phpstan-import-type QuestionInput from QuestionRules
 *
 * @phpstan-type Draft array{number: int, stem: string, meta: array<string, string>, options: list<array{string, bool}>, answers: list<string>}
 */
final readonly class WordQuestionImport
{
    private const string W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function __construct(
        private QuestionService $questions,
        private FilesApi $files,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private AuditTrail $audit,
    ) {}

    /** @return array{questions: int, valid: int, problems: list<array{question: int, code: string, message: string, field: string|null}>, createdIds: list<string>, committed: bool} */
    public function run(string $fileId, string $subjectId, ?string $gradeNodeId, bool $commit): array
    {
        $file = $this->files->requireOwnReadyFile($fileId, FilePurpose::Import);
        if (! str_ends_with(strtolower($file->fileName), '.docx')) {
            throw new DomainProblem('invalid-file', 'Upload a .docx made from the template');
        }
        $stream = $this->files->open($fileId);
        try {
            $bytes = (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
        $drafts = self::parse($bytes);
        if ($drafts === []) {
            throw new DomainProblem('no-questions', 'No paragraph uses the TaallamQuestion style');
        }
        if (count($drafts) > 500) {
            throw new DomainProblem('too-many-questions', 'At most 500 questions per file');
        }
        if ($this->academic->subject($subjectId) === null) {
            throw new DomainProblem('invalid-question', 'Unknown subject');
        }
        $codes = $this->curriculum->syllabusNodesByCode($subjectId, $gradeNodeId);
        $problems = [];
        $writes = [];
        foreach ($drafts as $d) {
            try {
                $w = self::toWrite($d, $subjectId, $gradeNodeId, $codes);
                QuestionRules::validate($w);
                $writes[] = $w;
            } catch (DomainProblem $e) {
                $field = $e->properties()['field'] ?? null;
                $problems[] = ['question' => $d['number'], 'code' => $e->problemCode(), 'message' => $e->getMessage(), 'field' => is_string($field) ? $field : null];
            }
        }
        if (! $commit || $problems !== []) {
            return ['questions' => count($drafts), 'valid' => count($writes), 'problems' => $problems, 'createdIds' => [], 'committed' => false];
        }
        $ids = TenantDB::transaction(fn (): array => array_map(fn (array $w): string => $this->questions->createRaw($w, 'IMPORT'), $writes));
        $this->audit->record('question.import-word', 'Question', null, after: ['count' => count($ids), 'fileId' => $fileId]);

        return ['questions' => count($drafts), 'valid' => count($writes), 'problems' => [], 'createdIds' => $ids, 'committed' => true];
    }

    /**
     * The questions of a .docx, by paragraph style.
     *
     * @return list<Draft>
     */
    public static function parse(string $docx): array
    {
        [$document, $styles] = self::open($docx);
        $names = [];
        if ($styles !== null) {
            $sx = new DOMXPath($styles);
            $sx->registerNamespace('w', self::W);
            foreach ($sx->query('//w:style') ?: [] as $s) {
                if ($s instanceof DOMElement) {
                    $name = ($sx->query('w:name', $s) ?: null)?->item(0);
                    $names[$s->getAttributeNS(self::W, 'styleId')] = $name instanceof DOMElement ? $name->getAttributeNS(self::W, 'val') : '';
                }
            }
        }
        $x = new DOMXPath($document);
        $x->registerNamespace('w', self::W);
        $out = [];
        $current = null;
        foreach ($x->query('//w:body//w:p') ?: [] as $p) {
            if (! $p instanceof DOMElement) {
                continue;
            }
            $styleNode = ($x->query('w:pPr/w:pStyle', $p) ?: null)?->item(0);
            $styleId = $styleNode instanceof DOMElement ? $styleNode->getAttributeNS(self::W, 'val') : '';
            $style = strtolower(str_replace(' ', '', ($names[$styleId] ?? '') !== '' ? $names[$styleId] : $styleId));
            $text = '';
            foreach ($x->query('.//w:t|.//w:tab|.//w:br', $p) ?: [] as $t) {
                if ($t instanceof DOMElement) {
                    $text .= $t->localName === 't' ? $t->textContent : ($t->localName === 'tab' ? "\t" : "\n");
                }
            }
            $text = trim($text);
            if (str_ends_with($style, 'taallamquestion')) {
                if ($current !== null) {
                    $out[] = $current;
                }
                $current = ['number' => count($out) + 1, 'stem' => $text, 'meta' => [], 'options' => [], 'answers' => []];
            } elseif ($current === null) {
                continue;
            } elseif (str_ends_with($style, 'taallammeta')) {
                foreach (preg_split('/[;|؛]/u', $text) ?: [] as $part) {
                    $kv = explode(':', $part, 2);
                    if (count($kv) === 2) {
                        $current['meta'][mb_strtolower(trim($kv[0]))] = trim($kv[1]);
                    }
                }
            } elseif (str_ends_with($style, 'taallamcorrect')) {
                $current['options'][] = [$text, true];
            } elseif (str_ends_with($style, 'taallamoption')) {
                $current['options'][] = [$text, false];
            } elseif (str_ends_with($style, 'taallamanswer')) {
                if ($text !== '') {
                    $current['answers'][] = $text;
                }
            } elseif ($text !== '' && $current['options'] === [] && $current['answers'] === []) {
                $current['stem'] .= "\n".$text;
            }
        }
        if ($current !== null) {
            $out[] = $current;
        }

        return $out;
    }

    /**
     * @param  Draft  $d
     * @return QuestionInput
     */
    private static function toWrite(array $d, string $subjectId, ?string $gradeNodeId, SyllabusCodes $codes): array
    {
        $meta = static function (string ...$keys) use ($d): ?string {
            foreach ($keys as $k) {
                if (isset($d['meta'][$k])) {
                    return $d['meta'][$k];
                }
            }

            return null;
        };
        $bad = static fn (string $field, string $message): never => throw new DomainProblem('invalid-question', $message, ['field' => $field]);
        $rawType = $meta('type', 'النوع');
        if ($rawType !== null) {
            $type = ImportText::type($rawType) ?? $bad('type', 'Unknown question type');
        } elseif ($d['options'] !== []) {
            $type = count(array_filter($d['options'], static fn (array $o): bool => $o[1])) > 1 ? 'MULTIPLE_CHOICE' : 'SINGLE_CHOICE';
        } else {
            $type = 'ESSAY';
        }
        $rawMarks = $meta('marks', 'الدرجة');
        $marks = $rawMarks === null ? '1' : (ImportText::decimal($rawMarks) ?? $bad('marks', 'Marks must be a number'));
        $rawDifficulty = $meta('difficulty', 'الصعوبة');
        $difficulty = $rawDifficulty === null ? 3 : (ImportChecks::parseInt($rawDifficulty) ?? $bad('difficulty', 'Difficulty is 1 to 5'));
        $rawBloom = $meta('bloom', 'بلوم', 'المستوى');
        $bloom = $rawBloom === null ? null : strtoupper($rawBloom);
        if ($bloom !== null && ! in_array($bloom, QuestionRules::BLOOM_LEVELS, true)) {
            $bad('bloom', 'Unknown Bloom level');
        }
        $rawUnit = $meta('unit', 'الوحدة');
        $unit = $rawUnit === null ? null : ($codes->units[$rawUnit] ?? $bad('unit', 'No unit with this code'));
        $rawLesson = $meta('lesson', 'الدرس');
        $lesson = $rawLesson === null ? null : ($codes->lessons[$rawLesson] ?? $bad('lesson', 'No lesson with this code'));
        $a = $d['answers'];
        $spec = match ($type) {
            'TRUE_FALSE' => ['value' => ImportText::bool($a[0] ?? null) ?? $bad('answer', 'Write صح or خطأ in a TaallamAnswer paragraph')],
            'NUMERIC' => ($a === [] ? null : ImportText::numeric($a[0])) ?? $bad('answer', 'Write the number in a TaallamAnswer paragraph'),
            'FILL_BLANK' => ['blanks' => array_map(QuestionImportHandler::alternatives(...), $a)],
            'SHORT_ANSWER' => ['accepted' => array_merge([], ...array_map(QuestionImportHandler::alternatives(...), $a))],
            'MATCHING' => ['pairs' => array_map(QuestionImportHandler::pair(...), $a)],
            'ORDERING' => ['items' => $a],
            default => null,
        };
        $rubric = null;
        if ($type === 'ESSAY' && $a !== []) {
            $rubric = ['criteria' => array_map(static function (string $c) use ($bad): array {
                $parts = explode('=', $c, 2);
                $m = isset($parts[1]) ? ImportText::decimal($parts[1]) : null;

                return ['title' => trim($parts[0]), 'marks' => $m === null ? $bad('answer', 'Write rubric lines as criterion = marks') : (str_contains($m, '.') ? (float) $m : (int) $m)];
            }, $a)];
        }

        return [
            'subjectId' => $subjectId, 'gradeNodeId' => $gradeNodeId ?? ($lesson !== null ? $lesson->gradeNodeId : $unit?->gradeNodeId), 'unitId' => $lesson !== null ? $lesson->unitId : $unit?->id,
            'lessonId' => $lesson?->id, 'objectiveId' => null, 'type' => $type, 'difficulty' => $difficulty, 'bloomLevel' => $bloom, 'defaultMarks' => $marks,
            'lang' => $meta('lang', 'اللغة') ?? 'ar', 'tags' => QuestionImportHandler::tags($meta('tags', 'الوسوم')), 'stem' => ImportText::doc($d['stem']),
            'options' => array_map(static fn (array $o): array => ['body' => ImportText::doc($o[0]), 'correct' => $o[1], 'fixed' => false], $d['options']),
            'answerSpec' => $spec, 'rubric' => $rubric,
        ];
    }

    /** The Word template: the five styles, how to use them, and one example of each common type. */
    public static function template(): string
    {
        $paras = [
            ['قالب استيراد أسئلة تعلّم — استخدم الأنماط (Styles) لتحديد أجزاء كل سؤال:', null],
            ['TaallamQuestion: بداية سؤال جديد · TaallamMeta: النوع والدرجة والصعوبة · TaallamOption: اختيار · TaallamCorrect: الاختيار الصحيح · TaallamAnswer: إجابة الأنواع الأخرى', null],
            ['اكتب المعادلات بين علامتي $ مثل $\\frac{1}{2}$. احذف هذه الأمثلة واكتب أسئلتك.', null],
            ['ناتج $\\frac{1}{2} + \\frac{1}{4}$ يساوي:', 'TaallamQuestion'],
            ['type: SINGLE_CHOICE; marks: 1; difficulty: 2', 'TaallamMeta'],
            ['$\\frac{3}{4}$', 'TaallamCorrect'],
            ['$\\frac{2}{6}$', 'TaallamOption'],
            ['$\\frac{1}{8}$', 'TaallamOption'],
            ['العدد 7 عدد أولي.', 'TaallamQuestion'],
            ['type: TRUE_FALSE; marks: 1', 'TaallamMeta'],
            ['صح', 'TaallamAnswer'],
            ['أوجد قيمة $x$ إذا كان $2x + 3 = 11$', 'TaallamQuestion'],
            ['type: NUMERIC; marks: 2; difficulty: 3', 'TaallamMeta'],
            ['4', 'TaallamAnswer'],
            ['اشرح خطوات جمع كسرين مختلفي المقام مع مثال.', 'TaallamQuestion'],
            ['type: ESSAY; marks: 4', 'TaallamMeta'],
            ['توحيد المقامات = 2', 'TaallamAnswer'],
            ['صحة المثال = 2', 'TaallamAnswer'],
        ];
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $body = '';
        foreach ($paras as [$text, $style]) {
            $body .= '<w:p><w:pPr>'.($style === null ? '' : '<w:pStyle w:val="'.$style.'"/>').'<w:bidi/></w:pPr>'
                .'<w:r><w:rPr><w:rtl/></w:rPr><w:t xml:space="preserve">'.$esc($text).'</w:t></w:r></w:p>';
        }
        $styles = '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>';
        foreach (['TaallamQuestion' => '1F4E79', 'TaallamMeta' => '7F7F7F', 'TaallamOption' => '000000', 'TaallamCorrect' => '00703C', 'TaallamAnswer' => '7030A0'] as $id => $color) {
            $styles .= '<w:style w:type="paragraph" w:customStyle="1" w:styleId="'.$id.'"><w:name w:val="'.$id.'"/><w:basedOn w:val="Normal"/><w:qFormat/>'
                .'<w:pPr><w:bidi/></w:pPr><w:rPr>'.($id === 'TaallamQuestion' ? '<w:b/>' : '').'<w:color w:val="'.$color.'"/><w:rtl/></w:rPr></w:style>';
        }
        $ns = 'xmlns:w="'.self::W.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.$ns.'><w:body>'.$body
                .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/><w:bidi/></w:sectPr></w:body></w:document>',
            'word/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles '.$ns.'>'.$styles.'</w:styles>',
        ];
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            throw new RuntimeException('No temporary file');
        }
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::OVERWRITE);
            foreach ($files as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            File::delete($path);
        }
    }

    /** @return array{DOMDocument, DOMDocument|null} the document and its styles */
    private static function open(string $docx): array
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        if ($path === false) {
            throw new RuntimeException('No temporary file');
        }
        try {
            file_put_contents($path, $docx);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new DomainProblem('invalid-file', 'Upload a .docx made from the template');
            }
            $document = $zip->getFromName('word/document.xml');
            $styles = $zip->getFromName('word/styles.xml');
            $zip->close();
        } finally {
            File::delete($path);
        }
        if (! is_string($document)) {
            throw new DomainProblem('invalid-file', 'Upload a .docx made from the template');
        }

        return [self::xml($document) ?? throw new DomainProblem('invalid-file', 'Upload a .docx made from the template'), is_string($styles) ? self::xml($styles) : null];
    }

    private static function xml(string $s): ?DOMDocument
    {
        $d = new DOMDocument;
        $ok = @$d->loadXML($s, LIBXML_NONET);

        return $ok ? $d : null;
    }
}
