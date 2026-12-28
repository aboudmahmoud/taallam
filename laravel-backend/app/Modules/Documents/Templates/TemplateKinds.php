<?php

declare(strict_types=1);

namespace App\Modules\Documents\Templates;

use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\TrustedHtml;

/** The kinds of paper an institution may lay out, with their fields, samples and starters (Kotlin `TemplateKinds`). */
final class TemplateKinds
{
    private const string LETTERHEAD = '<div class="letterhead">{{#logo}}<img class="logo" src="{{logo}}" alt="">{{/logo}}<div class="school-name">{{school}}</div></div>';

    private const string LETTERHEAD_CSS = ".letterhead { display: flex; align-items: center; gap: 4mm; border-bottom: 2px solid #243B8C; padding-bottom: 3mm; margin-bottom: 5mm; }\n"
        .".logo { height: 16mm; }\n"
        .".school-name { font-size: 16pt; font-weight: 700; color: #243B8C; }\n";

    private const string TABLE_CSS = "table.grid { width: 100%; border-collapse: collapse; margin: 3mm 0; }\n"
        ."table.grid th, table.grid td { border: 1px solid #777; padding: 2mm 3mm; text-align: start; }\n"
        ."table.grid th { background: #E8ECF8; }\n";

    /** A 2 × 2 checkered GIF in place of a QR code in previews. */
    private const string PIXEL = 'data:image/gif;base64,R0lGODdhAgACAIAAAAAAAP///ywAAAAAAgACAAACAkQKADs=';

    /** @var array<string, KindInfo>|null */
    private static ?array $all = null;

    /** @return array<string, KindInfo> by DocumentKind value */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    public static function get(DocumentKind $kind): ?KindInfo
    {
        return self::all()[$kind->value] ?? null;
    }

    /** @return array<string, array{ar: string, en: string}> why a kind has no template, for the kinds that do not */
    public static function unsupported(): array
    {
        return [
            DocumentKind::BubbleSheet->value => ['ar' => 'ورقة التظليل ثابتة لأن القارئ يعتمد على مواضع علاماتها', 'en' => 'Bubble sheets are fixed: the scanner relies on where their marks are'],
            DocumentKind::Invoice->value => ['ar' => 'النظام لا يطبع الفواتير، يطبع إيصالاتها', 'en' => 'The system prints receipts, not invoices'],
            DocumentKind::Statement->value => ['ar' => 'كشف الحساب يصدر من التقارير المالية', 'en' => 'Statements come from the finance reports'],
            DocumentKind::Payslip->value => ['ar' => 'النظام لا يطبع قسائم الرواتب', 'en' => 'The system does not print payslips'],
        ];
    }

    private static function f(string $key, string $ar, string $en, TemplateField ...$children): TemplateField
    {
        return new TemplateField($key, ['ar' => $ar, 'en' => $en], $children === [] ? null : array_values($children));
    }

    /** @return list<TemplateField> */
    private static function common(): array
    {
        return [
            self::f('school', 'اسم المؤسسة', 'Institution'), self::f('logo', 'الشعار (لخاصية src)', 'Logo (for src)'), self::f('primaryColor', 'اللون الأساسي', 'Main colour'),
            self::f('date', 'تاريخ اليوم', "Today's date"),
        ];
    }

    private static function content(): TemplateField
    {
        return self::f('content', 'المحتوى كما يرتبه النظام', 'The content as the system lays it out');
    }

    private static function t(bool $ar, string $a, string $e): string
    {
        return $ar ? $a : $e;
    }

    /**
     * @param  list<string>  $heads
     * @param  list<string>  ...$rows
     */
    private static function sampleTable(array $heads, array ...$rows): string
    {
        return '<table style="width:100%;border-collapse:collapse" border="1"><tr>'.implode('', array_map(static fn (string $h): string => "<th>{$h}</th>", $heads)).'</tr>'
            .implode('', array_map(static fn (array $r): string => '<tr>'.implode('', array_map(static fn (string $c): string => "<td>{$c}</td>", $r)).'</tr>', $rows)).'</table>';
    }

    /** @param \Closure(bool): string $body */
    private static function examKind(string $ar, string $en, \Closure $body, bool $landscape = false): KindInfo
    {
        $fields = [
            self::f('title', 'عنوان الامتحان', 'Exam title'), self::f('subject', 'المادة', 'Subject'), self::f('grade', 'الصف', 'Grade'), self::f('term', 'الفصل الدراسي', 'Term'),
            self::f('branch', 'الفرع', 'Branch'), self::f('durationMin', 'المدة بالدقائق', 'Minutes'), self::f('totalMarks', 'الدرجة الكلية', 'Total marks'),
            self::f('heldOn', 'تاريخ الامتحان', 'Exam date'), self::f('variant', 'النموذج', 'Version'), self::f('header', 'ترويسة الامتحان الأصلية', 'The built-in exam heading'), self::content(),
            ...self::common(),
        ];
        $sample = static fn (bool $a): array => [
            'title' => self::t($a, 'امتحان الشهر الأول', 'First monthly exam'), 'subject' => self::t($a, 'الرياضيات', 'Mathematics'),
            'grade' => self::t($a, 'الصف الأول الإعدادي', 'Grade 7'), 'term' => self::t($a, 'الفصل الأول', 'First term'), 'branch' => self::t($a, 'الفرع الرئيسي', 'Main branch'),
            'durationMin' => 60, 'totalMarks' => 20, 'heldOn' => '2026-11-15', 'variant' => 'A',
            'header' => new TrustedHtml(self::t($a, '<p><b>الرياضيات — الصف الأول الإعدادي</b> (60 دقيقة، 20 درجة)</p>', '<p><b>Mathematics — Grade 7</b> (60 minutes, 20 marks)</p>')),
            'content' => new TrustedHtml($body($a)),
        ];

        return new KindInfo(['ar' => $ar, 'en' => $en], $fields, $sample, static fn (bool $a): string => self::LETTERHEAD."\n{{{header}}}\n{{{content}}}", self::LETTERHEAD_CSS, landscape: $landscape);
    }

    /** @return list<TemplateField> */
    private static function resultFields(): array
    {
        return [
            self::f('subject', 'المادة', 'Subject'), self::f('percent', 'النسبة', 'Percent'), self::f('grade', 'التقدير', 'Grade'), self::f('rank', 'الترتيب', 'Rank'),
            self::f('classAverage', 'متوسط الفصل', 'Class average'), self::f('verdict', 'النتيجة', 'Result'),
        ];
    }

    /** @return list<array<string, string>> */
    private static function sampleResults(bool $ar): array
    {
        return [
            ['subject' => self::t($ar, 'اللغة العربية', 'Arabic'), 'percent' => '91.50', 'grade' => 'A', 'rank' => '3 / 28', 'classAverage' => '78.20', 'verdict' => self::t($ar, 'ناجح', 'Pass')],
            ['subject' => self::t($ar, 'الرياضيات', 'Mathematics'), 'percent' => '84.00', 'grade' => 'B', 'rank' => '7 / 28', 'classAverage' => '71.40', 'verdict' => self::t($ar, 'ناجح', 'Pass')],
        ];
    }

    private static function resultTable(bool $ar): string
    {
        $heads = $ar ? ['المادة', 'النسبة', 'التقدير', 'الترتيب', 'متوسط الفصل', 'النتيجة'] : ['Subject', 'Percent', 'Grade', 'Rank', 'Class average', 'Result'];

        return "<table class=\"grid\">\n  <thead><tr>".implode('', array_map(static fn (string $h): string => "<th>{$h}</th>", $heads))."</tr></thead>\n"
            ."  <tbody>{{#results}}<tr><td>{{subject}}</td><td>{{percent}}</td><td>{{grade}}</td><td>{{rank}}</td><td>{{classAverage}}</td><td>{{verdict}}</td></tr>{{/results}}</tbody>\n"
            .'</table>';
    }

    /** @return array{studentName: string, studentCode: string} */
    private static function person(bool $ar): array
    {
        return ['studentName' => self::t($ar, 'أحمد محمد علي', 'Ahmed Mohamed Ali'), 'studentCode' => '2601-00012'];
    }

    /** @return list<TemplateField> */
    private static function receiptFields(): array
    {
        return [
            self::f('branch', 'الفرع', 'Branch'), self::f('number', 'رقم الإيصال', 'Receipt number'), self::f('issuedAt', 'وقت الإصدار', 'Issued at'), self::f('studentName', 'اسم الطالب', 'Student'),
            self::f('studentCode', 'كود الطالب', 'Student code'), self::f('amount', 'المبلغ والعملة', 'Amount'), self::f('method', 'طريقة السداد', 'Method'), self::f('reference', 'المرجع', 'Reference'),
            self::f('cashier', 'الكاشير', 'Cashier'), self::f('statusNote', 'ملغي أو مسترد', 'Cancelled or refunded'), self::f('offline', 'صدر دون اتصال', 'Issued offline'),
            self::f('footer', 'تذييل الإيصال من الإعدادات', 'Receipt footer from settings'),
            self::f('lines', 'الفواتير المسددة', 'Invoices paid', self::f('invoice', 'رقم الفاتورة', 'Invoice'), self::f('lineAmount', 'المبلغ', 'Amount')),
            ...self::common(),
        ];
    }

    /** @return array<string, mixed> */
    private static function receiptSample(bool $ar): array
    {
        return [
            ...self::person($ar),
            'branch' => self::t($ar, 'الفرع الرئيسي', 'Main branch'), 'number' => 'R-2026-000145', 'issuedAt' => '2026-12-11 10:30', 'amount' => '1500.00 EGP',
            'method' => self::t($ar, 'نقدي', 'Cash'), 'reference' => null, 'cashier' => self::t($ar, 'منى حسن', 'Mona Hassan'), 'statusNote' => null, 'offline' => false,
            'footer' => self::t($ar, 'شكرًا لكم', 'Thank you'),
            'lines' => [['invoice' => 'INV-2026-000311', 'lineAmount' => '1000.00'], ['invoice' => 'INV-2026-000312', 'lineAmount' => '500.00']],
        ];
    }

    private static function receiptHtml(bool $ar, bool $thermal): string
    {
        $t = static fn (string $a, string $e): string => self::t($ar, $a, $e);
        $head = $thermal ? '<div class="center"><b>{{school}}</b><br>{{branch}}</div>' : self::LETTERHEAD;

        return $head."\n"
            .'<h1>'.$t('إيصال استلام', 'Receipt')." <bdi>{{number}}</bdi></h1>\n"
            ."{{#statusNote}}<p class=\"stamp\">{{statusNote}}</p>{{/statusNote}}\n"
            .'<p>'.$t('التاريخ', 'Date').": <bdi>{{issuedAt}}</bdi></p>\n"
            .'<p>'.$t('الطالب', 'Student').": {{studentName}} <bdi>{{studentCode}}</bdi></p>\n"
            .'<p>'.$t('طريقة السداد', 'Method').": {{method}}{{#reference}} — <bdi>{{reference}}</bdi>{{/reference}}</p>\n"
            ."<table class=\"grid\">\n"
            ."  <tbody>{{#lines}}<tr><td><bdi>{{invoice}}</bdi></td><td><bdi>{{lineAmount}}</bdi></td></tr>{{/lines}}\n"
            .'  <tr class="total"><td>'.$t('الإجمالي', 'Total')."</td><td><bdi>{{amount}}</bdi></td></tr></tbody>\n"
            ."</table>\n"
            .'{{#cashier}}<p>'.$t('الكاشير', 'Cashier').": {{cashier}}</p>{{/cashier}}\n"
            .'{{#offline}}<p>'.$t('صدر دون اتصال من دفتر إيصالات محجوز', 'Issued offline from a reserved receipt book')."</p>{{/offline}}\n"
            .'{{#footer}}<p class="center">{{footer}}</p>{{/footer}}';
    }

    /** @return array<string, KindInfo> */
    private static function build(): array
    {
        $subjectPercent = static fn (bool $ar): TrustedHtml => new TrustedHtml(self::sampleTable(
            $ar ? ['المادة', 'النسبة'] : ['Subject', 'Percent'], [self::t($ar, 'الرياضيات', 'Mathematics'), '84.00'],
        ));

        return [
            DocumentKind::Exam->value => self::examKind('ورقة الامتحان', 'Exam paper', static fn (bool $ar): string => $ar
                ? '<p>1. أوجد ناتج 7 × 8</p><p>2. اذكر خواص المستطيل</p>' : '<p>1. Work out 7 × 8</p><p>2. List the properties of a rectangle</p>'),
            DocumentKind::AnswerKey->value => self::examKind('نموذج الإجابة', 'Answer key', static fn (bool $ar): string => self::sampleTable(
                $ar ? ['م', 'الإجابة', 'الدرجة'] : ['No.', 'Answer', 'Marks'], ['1', '56', '2'], ['2', 'B', '1'],
            )),
            DocumentKind::Rubric->value => self::examKind('معايير التصحيح', 'Marking rubric', static fn (bool $ar): string => self::sampleTable(
                $ar ? ['المعيار', 'الوصف', 'الدرجة'] : ['Criterion', 'Description', 'Marks'], [self::t($ar, 'الفكرة', 'Idea'), self::t($ar, 'واضحة ومترابطة', 'Clear and connected'), '5'],
            )),
            DocumentKind::SeatingPlan->value => self::examKind('خريطة الجلوس', 'Seating plan', static fn (bool $ar): string => self::sampleTable(
                ['1', '2', '3'], $ar ? ['أحمد', 'سارة', 'يوسف'] : ['Ahmed', 'Sara', 'Youssef'],
            ), landscape: true),
            DocumentKind::HallList->value => self::examKind('كشف اللجنة', 'Hall list', static fn (bool $ar): string => self::sampleTable(
                $ar ? ['المقعد', 'الاسم', 'التوقيع'] : ['Seat', 'Name', 'Signature'], ['1', self::t($ar, 'أحمد محمد', 'Ahmed Mohamed'), ''], ['2', self::t($ar, 'سارة علي', 'Sara Ali'), ''],
            )),
            DocumentKind::ReportCard->value => new KindInfo(
                ['ar' => 'شهادة الدرجات', 'en' => 'Report card'],
                [
                    self::f('studentName', 'اسم الطالب', 'Student'), self::f('studentCode', 'كود الطالب', 'Student code'), self::f('period', 'الفترة', 'Period'),
                    self::f('revision', 'رقم الإصدار', 'Revision'), self::f('revised', 'إصدار معدّل', 'Replaces an earlier one'),
                    self::f('results', 'نتائج المواد', 'Subject results', ...self::resultFields()), self::content(), ...self::common(),
                ],
                static fn (bool $ar): array => [
                    ...self::person($ar), 'period' => self::t($ar, 'الفصل الدراسي الأول', 'First term'), 'revision' => 1, 'revised' => false,
                    'results' => self::sampleResults($ar), 'content' => $subjectPercent($ar),
                ],
                static fn (bool $ar): string => self::LETTERHEAD."\n"
                    .'<h1>'.self::t($ar, 'شهادة درجات', 'Report card')." — {{period}}</h1>\n"
                    .'<p>'.self::t($ar, 'الطالب', 'Student').": <b>{{studentName}}</b> <bdi>{{studentCode}}</bdi></p>\n"
                    .self::resultTable($ar)."\n"
                    .'{{^results}}<p>'.self::t($ar, 'لا توجد نتائج منشورة لهذه الفترة.', 'No published results for this period.')."</p>{{/results}}\n"
                    .'{{#revised}}<p>'.self::t($ar, 'إصدار رقم {{revision}} — يحل محل الإصدارات السابقة', 'Revision {{revision}} — replaces earlier revisions')."</p>{{/revised}}\n"
                    .'<div class="signatures"><div>'.self::t($ar, 'ولي الأمر', 'Guardian').': ……………</div><div>'.self::t($ar, 'مدير المدرسة', 'Principal').": ……………</div></div>\n"
                    .'<p><bdi>{{date}}</bdi></p>',
                self::LETTERHEAD_CSS.self::TABLE_CSS."h1 { font-size: 18pt; text-align: center; }\n.signatures { display: flex; justify-content: space-between; margin-top: 16mm; }",
            ),
            DocumentKind::Transcript->value => new KindInfo(
                ['ar' => 'السجل الأكاديمي', 'en' => 'Transcript'],
                [
                    self::f('studentName', 'اسم الطالب', 'Student'), self::f('studentCode', 'كود الطالب', 'Student code'),
                    self::f('periods', 'الفترات', 'Periods', self::f('period', 'اسم الفترة', 'Period'), self::f('results', 'نتائج المواد', 'Subject results', ...self::resultFields())),
                    self::content(), ...self::common(),
                ],
                static fn (bool $ar): array => [
                    ...self::person($ar),
                    'periods' => [['period' => '2026/2027', 'results' => self::sampleResults($ar)], ['period' => '2025/2026', 'results' => self::sampleResults($ar)]],
                    'content' => $subjectPercent($ar),
                ],
                static fn (bool $ar): string => self::LETTERHEAD."\n"
                    .'<h1>'.self::t($ar, 'السجل الأكاديمي', 'Transcript')."</h1>\n"
                    .'<p>'.self::t($ar, 'الطالب', 'Student').": <b>{{studentName}}</b> <bdi>{{studentCode}}</bdi></p>\n"
                    ."{{#periods}}<h3>{{period}}</h3>\n"
                    .self::resultTable($ar)."{{/periods}}\n"
                    .'<p><bdi>{{date}}</bdi></p>',
                self::LETTERHEAD_CSS.self::TABLE_CSS.'h1 { font-size: 18pt; text-align: center; }',
            ),
            DocumentKind::Certificate->value => new KindInfo(
                ['ar' => 'شهادة تقدير أو إتمام', 'en' => 'Certificate'],
                [
                    self::f('title', 'عنوان الشهادة', 'Title'), self::f('holderName', 'اسم صاحب الشهادة', 'Holder'), self::f('text', 'نص الشهادة', 'Certificate text'),
                    self::f('signatory', 'الموقّع', 'Signatory'), self::f('code', 'رمز التحقق', 'Verification code'), self::f('qr', 'رمز QR للتحقق (لخاصية src)', 'Verification QR (for src)'),
                    self::content(), ...self::common(),
                ],
                static fn (bool $ar): array => [
                    'title' => self::t($ar, 'شهادة تقدير', 'Certificate of merit'), 'holderName' => self::t($ar, 'سارة علي حسن', 'Sara Ali Hassan'),
                    'text' => new TrustedHtml(self::t($ar, 'تشهد الإدارة بأن الطالبة <b>سارة علي حسن</b> قد أتمت البرنامج بتفوق.', 'This certifies that <b>Sara Ali Hassan</b> completed the programme with distinction.')),
                    'signatory' => self::t($ar, 'مدير المؤسسة', 'Director'), 'code' => 'demo-XXXXXXXXXXXXXXXX', 'qr' => self::PIXEL,
                    'content' => new TrustedHtml(self::t($ar, '<h1>شهادة تقدير</h1>', '<h1>Certificate of merit</h1>')),
                ],
                static fn (bool $ar): string => "<div class=\"frame\">\n"
                    ."  {{#logo}}<img class=\"logo\" src=\"{{logo}}\" alt=\"\">{{/logo}}\n"
                    ."  <div class=\"school-name\">{{school}}</div>\n"
                    ."  <h1>{{title}}</h1>\n"
                    ."  <p class=\"text\">{{{text}}}</p>\n"
                    ."  <div class=\"foot\">\n"
                    ."    <div>{{signatory}}<br>……………………</div><div><bdi>{{date}}</bdi></div>\n"
                    .'    <div class="verify"><img class="qr" src="{{qr}}" alt=""><br><bdi>{{code}}</bdi><br>'.self::t($ar, 'امسح الرمز للتحقق', 'Scan to verify')."</div>\n"
                    ."  </div>\n"
                    .'</div>',
                ".frame { border: 6px double #243B8C; padding: 12mm 18mm; height: 150mm; box-sizing: border-box; text-align: center; display: flex; flex-direction: column; align-items: center; }\n"
                .".logo { height: 18mm; }\n"
                .".school-name { font-size: 18pt; font-weight: 700; }\n"
                ."h1 { font-size: 30pt; margin: 6mm 0; color: #243B8C; }\n"
                .".text { font-size: 16pt; line-height: 2; flex: 1; }\n"
                .".foot { display: flex; justify-content: space-between; align-items: flex-end; width: 100%; }\n"
                .".verify { font-size: 8pt; }\n"
                .'.qr { width: 26mm; height: 26mm; }',
                pageNumbers: false, landscape: true,
            ),
            DocumentKind::ReceiptA4->value => new KindInfo(
                ['ar' => 'إيصال استلام A4', 'en' => 'Receipt, A4'], self::receiptFields(), self::receiptSample(...), static fn (bool $ar): string => self::receiptHtml($ar, false),
                self::LETTERHEAD_CSS.self::TABLE_CSS.".total td { font-weight: 700; }\n.center { text-align: center; }\n.stamp { color: #B00020; font-size: 20pt; font-weight: 700; text-align: center; }",
                pageNumbers: false,
            ),
            DocumentKind::Receipt80mm->value => new KindInfo(
                ['ar' => 'إيصال حراري 80 مم', 'en' => 'Receipt, 80 mm roll'], self::receiptFields(), self::receiptSample(...), static fn (bool $ar): string => self::receiptHtml($ar, true),
                "h1 { font-size: 11pt; text-align: center; margin: 2mm 0; }\n.center { text-align: center; }\n.stamp { font-size: 14pt; font-weight: 700; text-align: center; }\n"
                ."table.grid { width: 100%; border-collapse: collapse; }\ntable.grid td { border-top: 1px dashed #000; padding: 1mm 0; text-align: start; }\n.total td { font-weight: 700; font-size: 11pt; }",
                paperCss: '@page { size: 72mm 297mm; margin: 1mm 1.5mm; } html { font-size: 9pt; line-height: 1.4; }', pageNumbers: false,
            ),
            DocumentKind::IdCard->value => new KindInfo(
                ['ar' => 'بطاقة الطالب المطبوعة', 'en' => 'Printed student card'],
                [
                    self::f('branch', 'الفرع', 'Branch'), self::f('studentName', 'اسم الطالب', 'Student'), self::f('studentNameEn', 'الاسم بالإنجليزية', 'Name in English'),
                    self::f('studentCode', 'كود الطالب', 'Student code'), self::f('className', 'الفصل', 'Class'), self::f('validUntil', 'صالحة حتى', 'Valid until'),
                    self::f('photo', 'الصورة (لخاصية src)', 'Photo (for src)'), self::f('qr', 'رمز QR للبطاقة (لخاصية src)', 'Card QR (for src)'), ...self::common(),
                ],
                static fn (bool $ar): array => [
                    ...self::person($ar), 'branch' => self::t($ar, 'الفرع الرئيسي', 'Main branch'), 'studentNameEn' => 'Ahmed Mohamed Ali', 'className' => '1/A',
                    'validUntil' => '2027-06-30', 'photo' => null, 'qr' => self::PIXEL,
                ],
                static fn (bool $ar): string => "<div class=\"card\">\n"
                    ."  <div class=\"band\"><b>{{school}}</b><br>{{branch}}</div>\n"
                    ."  <div class=\"row\">\n"
                    ."    {{#photo}}<img class=\"photo\" src=\"{{photo}}\" alt=\"\">{{/photo}}{{^photo}}<div class=\"photo\"></div>{{/photo}}\n"
                    .'    <div class="who"><b>{{studentName}}</b><br>{{className}}<br><bdi>{{studentCode}}</bdi>{{#validUntil}}<br><small>'.self::t($ar, 'صالحة حتى', 'Valid until')." <bdi>{{validUntil}}</bdi></small>{{/validUntil}}</div>\n"
                    ."    <img class=\"qr\" src=\"{{qr}}\" alt=\"\">\n"
                    ."  </div>\n"
                    .'</div>',
                ".card { width: 85.6mm; height: 53.9mm; overflow: hidden; }\n"
                .".band { background: #243B8C; color: #fff; padding: 2mm 4mm; font-size: 8.5pt; }\n"
                .".row { display: flex; gap: 3mm; padding: 3mm 4mm; align-items: flex-start; }\n"
                .".photo { width: 18mm; height: 23mm; object-fit: cover; background: #eee; border: 1px solid #243B8C; }\n"
                .".who { flex: 1; font-size: 9pt; }\n"
                .'.qr { width: 22mm; height: 22mm; }',
                paperCss: '@page { size: 85.6mm 54mm; margin: 0; } html { font-size: 9pt; line-height: 1.4; }', pageNumbers: false,
            ),
        ];
    }
}
