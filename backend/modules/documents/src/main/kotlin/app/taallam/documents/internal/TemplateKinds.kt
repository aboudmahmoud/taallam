package app.taallam.documents.internal

import app.taallam.documents.DocumentKind
import app.taallam.documents.TrustedHtml
import app.taallam.kernel.LocalizedText

/** A field a template may use; [fields] are the columns of a repeated part. */
data class TemplateField(val key: String, val label: LocalizedText, val fields: List<TemplateField>? = null)

/** What a kind of document offers: its fields, example values for previews, and a layout to start from. */
internal class KindInfo(
    val label: LocalizedText,
    val fields: List<TemplateField>,
    val sample: (ar: Boolean) -> Map<String, Any?>,
    val starterHtml: (ar: Boolean) -> String,
    val starterCss: String,
    /** Size and margins of the paper, before the template's own CSS. */
    val paperCss: String = "",
    val pageNumbers: Boolean = true,
    val landscape: Boolean = false,
)

internal object TemplateKinds {
    private fun f(key: String, ar: String, en: String, vararg children: TemplateField) = TemplateField(key, LocalizedText(ar, en), children.toList().ifEmpty { null })

    private val common = listOf(
        f("school", "اسم المؤسسة", "Institution"), f("logo", "الشعار (لخاصية src)", "Logo (for src)"), f("primaryColor", "اللون الأساسي", "Main colour"), f("date", "تاريخ اليوم", "Today's date"),
    )
    private val content = f("content", "المحتوى كما يرتبه النظام", "The content as the system lays it out")

    private const val LETTERHEAD = """<div class="letterhead">{{#logo}}<img class="logo" src="{{logo}}" alt="">{{/logo}}<div class="school-name">{{school}}</div></div>"""
    private const val LETTERHEAD_CSS = """.letterhead { display: flex; align-items: center; gap: 4mm; border-bottom: 2px solid #0F6E56; padding-bottom: 3mm; margin-bottom: 5mm; }
.logo { height: 16mm; }
.school-name { font-size: 16pt; font-weight: 700; color: #0F6E56; }
"""
    private const val TABLE_CSS = """table.grid { width: 100%; border-collapse: collapse; margin: 3mm 0; }
table.grid th, table.grid td { border: 1px solid #777; padding: 2mm 3mm; text-align: start; }
table.grid th { background: #E7F2EE; }
"""

    // ── exam papers ──

    private val exam = listOf(
        f("title", "عنوان الامتحان", "Exam title"), f("subject", "المادة", "Subject"), f("grade", "الصف", "Grade"), f("term", "الفصل الدراسي", "Term"), f("branch", "الفرع", "Branch"),
        f("durationMin", "المدة بالدقائق", "Minutes"), f("totalMarks", "الدرجة الكلية", "Total marks"), f("heldOn", "تاريخ الامتحان", "Exam date"),
        f("variant", "النموذج", "Version"), f("header", "ترويسة الامتحان الأصلية", "The built-in exam heading"), content,
    ) + common

    private fun examSample(body: (Boolean) -> String): (Boolean) -> Map<String, Any?> = { ar ->
        mapOf(
            "title" to if (ar) "امتحان الشهر الأول" else "First monthly exam", "subject" to if (ar) "الرياضيات" else "Mathematics", "grade" to if (ar) "الصف الأول الإعدادي" else "Grade 7",
            "term" to if (ar) "الفصل الأول" else "First term", "branch" to if (ar) "الفرع الرئيسي" else "Main branch", "durationMin" to 60, "totalMarks" to 20, "heldOn" to "2026-11-15", "variant" to "A",
            "header" to TrustedHtml(if (ar) "<p><b>الرياضيات — الصف الأول الإعدادي</b> (60 دقيقة، 20 درجة)</p>" else "<p><b>Mathematics — Grade 7</b> (60 minutes, 20 marks)</p>"),
            "content" to TrustedHtml(body(ar)),
        )
    }

    private fun examKind(ar: String, en: String, landscape: Boolean = false, sampleBody: (Boolean) -> String) = KindInfo(
        LocalizedText(ar, en), exam, examSample(sampleBody), { "$LETTERHEAD\n{{{header}}}\n{{{content}}}" }, LETTERHEAD_CSS, landscape = landscape,
    )

    private fun sampleTable(heads: List<String>, vararg rows: List<String>) =
        "<table style=\"width:100%;border-collapse:collapse\" border=\"1\"><tr>${heads.joinToString("") { "<th>$it</th>" }}</tr>${rows.joinToString("") { r -> "<tr>${r.joinToString("") { "<td>$it</td>" }}</tr>" }}</table>"

    // ── results ──

    private fun resultFields() = arrayOf(
        f("subject", "المادة", "Subject"), f("percent", "النسبة", "Percent"), f("grade", "التقدير", "Grade"), f("rank", "الترتيب", "Rank"), f("classAverage", "متوسط الفصل", "Class average"), f("verdict", "النتيجة", "Result"),
    )

    private fun sampleResults(ar: Boolean) = listOf(
        mapOf("subject" to if (ar) "اللغة العربية" else "Arabic", "percent" to "91.50", "grade" to "A", "rank" to "3 / 28", "classAverage" to "78.20", "verdict" to if (ar) "ناجح" else "Pass"),
        mapOf("subject" to if (ar) "الرياضيات" else "Mathematics", "percent" to "84.00", "grade" to "B", "rank" to "7 / 28", "classAverage" to "71.40", "verdict" to if (ar) "ناجح" else "Pass"),
    )

    private fun resultTable(ar: Boolean) = """<table class="grid">
  <thead><tr>${(if (ar) listOf("المادة", "النسبة", "التقدير", "الترتيب", "متوسط الفصل", "النتيجة") else listOf("Subject", "Percent", "Grade", "Rank", "Class average", "Result")).joinToString("") { "<th>$it</th>" }}</tr></thead>
  <tbody>{{#results}}<tr><td>{{subject}}</td><td>{{percent}}</td><td>{{grade}}</td><td>{{rank}}</td><td>{{classAverage}}</td><td>{{verdict}}</td></tr>{{/results}}</tbody>
</table>"""

    private fun person(ar: Boolean) = mapOf("studentName" to if (ar) "أحمد محمد علي" else "Ahmed Mohamed Ali", "studentCode" to "2601-00012")

    // ── receipts ──

    private val receipt = listOf(
        f("branch", "الفرع", "Branch"), f("number", "رقم الإيصال", "Receipt number"), f("issuedAt", "وقت الإصدار", "Issued at"), f("studentName", "اسم الطالب", "Student"), f("studentCode", "كود الطالب", "Student code"),
        f("amount", "المبلغ والعملة", "Amount"), f("method", "طريقة السداد", "Method"), f("reference", "المرجع", "Reference"), f("cashier", "الكاشير", "Cashier"),
        f("statusNote", "ملغي أو مسترد", "Cancelled or refunded"), f("offline", "صدر دون اتصال", "Issued offline"), f("footer", "تذييل الإيصال من الإعدادات", "Receipt footer from settings"),
        f("lines", "الفواتير المسددة", "Invoices paid", f("invoice", "رقم الفاتورة", "Invoice"), f("lineAmount", "المبلغ", "Amount")),
    ) + common

    private val receiptSample: (Boolean) -> Map<String, Any?> = { ar ->
        person(ar) + mapOf(
            "branch" to if (ar) "الفرع الرئيسي" else "Main branch", "number" to "R-2026-000145", "issuedAt" to "2026-12-11 10:30", "amount" to "1500.00 EGP", "method" to if (ar) "نقدي" else "Cash",
            "reference" to null, "cashier" to if (ar) "منى حسن" else "Mona Hassan", "statusNote" to null, "offline" to false, "footer" to if (ar) "شكرًا لكم" else "Thank you",
            "lines" to listOf(mapOf("invoice" to "INV-2026-000311", "lineAmount" to "1000.00"), mapOf("invoice" to "INV-2026-000312", "lineAmount" to "500.00")),
        )
    }

    private fun receiptHtml(ar: Boolean, thermal: Boolean): String {
        fun t(a: String, e: String) = if (ar) a else e
        val head = if (thermal) "<div class=\"center\"><b>{{school}}</b><br>{{branch}}</div>" else LETTERHEAD
        return """$head
<h1>${t("إيصال استلام", "Receipt")} <bdi>{{number}}</bdi></h1>
{{#statusNote}}<p class="stamp">{{statusNote}}</p>{{/statusNote}}
<p>${t("التاريخ", "Date")}: <bdi>{{issuedAt}}</bdi></p>
<p>${t("الطالب", "Student")}: {{studentName}} <bdi>{{studentCode}}</bdi></p>
<p>${t("طريقة السداد", "Method")}: {{method}}{{#reference}} — <bdi>{{reference}}</bdi>{{/reference}}</p>
<table class="grid">
  <tbody>{{#lines}}<tr><td><bdi>{{invoice}}</bdi></td><td><bdi>{{lineAmount}}</bdi></td></tr>{{/lines}}
  <tr class="total"><td>${t("الإجمالي", "Total")}</td><td><bdi>{{amount}}</bdi></td></tr></tbody>
</table>
{{#cashier}}<p>${t("الكاشير", "Cashier")}: {{cashier}}</p>{{/cashier}}
{{#offline}}<p>${t("صدر دون اتصال من دفتر إيصالات محجوز", "Issued offline from a reserved receipt book")}</p>{{/offline}}
{{#footer}}<p class="center">{{footer}}</p>{{/footer}}"""
    }

    val all: Map<DocumentKind, KindInfo> = mapOf(
        DocumentKind.EXAM to examKind("ورقة الامتحان", "Exam paper") { ar -> if (ar) "<p>1. أوجد ناتج 7 × 8</p><p>2. اذكر خواص المستطيل</p>" else "<p>1. Work out 7 × 8</p><p>2. List the properties of a rectangle</p>" },
        DocumentKind.ANSWER_KEY to examKind("نموذج الإجابة", "Answer key") { ar -> sampleTable(if (ar) listOf("م", "الإجابة", "الدرجة") else listOf("No.", "Answer", "Marks"), listOf("1", "56", "2"), listOf("2", "B", "1")) },
        DocumentKind.RUBRIC to examKind("معايير التصحيح", "Marking rubric") { ar -> sampleTable(if (ar) listOf("المعيار", "الوصف", "الدرجة") else listOf("Criterion", "Description", "Marks"), listOf(if (ar) "الفكرة" else "Idea", if (ar) "واضحة ومترابطة" else "Clear and connected", "5")) },
        DocumentKind.SEATING_PLAN to examKind("خريطة الجلوس", "Seating plan", landscape = true) { ar -> sampleTable(listOf("1", "2", "3"), if (ar) listOf("أحمد", "سارة", "يوسف") else listOf("Ahmed", "Sara", "Youssef")) },
        DocumentKind.HALL_LIST to examKind("كشف اللجنة", "Hall list") { ar -> sampleTable(if (ar) listOf("المقعد", "الاسم", "التوقيع") else listOf("Seat", "Name", "Signature"), listOf("1", if (ar) "أحمد محمد" else "Ahmed Mohamed", ""), listOf("2", if (ar) "سارة علي" else "Sara Ali", "")) },
        DocumentKind.REPORT_CARD to KindInfo(
            LocalizedText("شهادة الدرجات", "Report card"),
            listOf(
                f("studentName", "اسم الطالب", "Student"), f("studentCode", "كود الطالب", "Student code"), f("period", "الفترة", "Period"), f("revision", "رقم الإصدار", "Revision"),
                f("revised", "إصدار معدّل", "Replaces an earlier one"), f("results", "نتائج المواد", "Subject results", *resultFields()), content,
            ) + common,
            { ar ->
                person(ar) + mapOf(
                    "period" to if (ar) "الفصل الدراسي الأول" else "First term", "revision" to 1, "revised" to false, "results" to sampleResults(ar),
                    "content" to TrustedHtml(sampleTable(if (ar) listOf("المادة", "النسبة") else listOf("Subject", "Percent"), listOf(if (ar) "الرياضيات" else "Mathematics", "84.00"))),
                )
            },
            { ar ->
                """$LETTERHEAD
<h1>${if (ar) "شهادة درجات" else "Report card"} — {{period}}</h1>
<p>${if (ar) "الطالب" else "Student"}: <b>{{studentName}}</b> <bdi>{{studentCode}}</bdi></p>
${resultTable(ar)}
{{^results}}<p>${if (ar) "لا توجد نتائج منشورة لهذه الفترة." else "No published results for this period."}</p>{{/results}}
{{#revised}}<p>${if (ar) "إصدار رقم {{revision}} — يحل محل الإصدارات السابقة" else "Revision {{revision}} — replaces earlier revisions"}</p>{{/revised}}
<div class="signatures"><div>${if (ar) "ولي الأمر" else "Guardian"}: ……………</div><div>${if (ar) "مدير المدرسة" else "Principal"}: ……………</div></div>
<p><bdi>{{date}}</bdi></p>"""
            },
            LETTERHEAD_CSS + TABLE_CSS + "h1 { font-size: 18pt; text-align: center; }\n.signatures { display: flex; justify-content: space-between; margin-top: 16mm; }",
        ),
        DocumentKind.TRANSCRIPT to KindInfo(
            LocalizedText("السجل الأكاديمي", "Transcript"),
            listOf(
                f("studentName", "اسم الطالب", "Student"), f("studentCode", "كود الطالب", "Student code"),
                f("periods", "الفترات", "Periods", f("period", "اسم الفترة", "Period"), f("results", "نتائج المواد", "Subject results", *resultFields())), content,
            ) + common,
            { ar ->
                person(ar) + mapOf(
                    "periods" to listOf(mapOf("period" to "2026/2027", "results" to sampleResults(ar)), mapOf("period" to "2025/2026", "results" to sampleResults(ar))),
                    "content" to TrustedHtml(sampleTable(if (ar) listOf("المادة", "النسبة") else listOf("Subject", "Percent"), listOf(if (ar) "الرياضيات" else "Mathematics", "84.00"))),
                )
            },
            { ar ->
                """$LETTERHEAD
<h1>${if (ar) "السجل الأكاديمي" else "Transcript"}</h1>
<p>${if (ar) "الطالب" else "Student"}: <b>{{studentName}}</b> <bdi>{{studentCode}}</bdi></p>
{{#periods}}<h3>{{period}}</h3>
${resultTable(ar)}{{/periods}}
<p><bdi>{{date}}</bdi></p>"""
            },
            LETTERHEAD_CSS + TABLE_CSS + "h1 { font-size: 18pt; text-align: center; }",
        ),
        DocumentKind.CERTIFICATE to KindInfo(
            LocalizedText("شهادة تقدير أو إتمام", "Certificate"),
            listOf(
                f("title", "عنوان الشهادة", "Title"), f("holderName", "اسم صاحب الشهادة", "Holder"), f("text", "نص الشهادة", "Certificate text"), f("signatory", "الموقّع", "Signatory"),
                f("code", "رمز التحقق", "Verification code"), f("qr", "رمز QR للتحقق (لخاصية src)", "Verification QR (for src)"), content,
            ) + common,
            { ar ->
                mapOf(
                    "title" to if (ar) "شهادة تقدير" else "Certificate of merit", "holderName" to if (ar) "سارة علي حسن" else "Sara Ali Hassan",
                    "text" to TrustedHtml(if (ar) "تشهد الإدارة بأن الطالبة <b>سارة علي حسن</b> قد أتمت البرنامج بتفوق." else "This certifies that <b>Sara Ali Hassan</b> completed the programme with distinction."),
                    "signatory" to if (ar) "مدير المؤسسة" else "Director", "code" to "demo-XXXXXXXXXXXXXXXX", "qr" to PIXEL, "content" to TrustedHtml(if (ar) "<h1>شهادة تقدير</h1>" else "<h1>Certificate of merit</h1>"),
                )
            },
            { ar ->
                """<div class="frame">
  {{#logo}}<img class="logo" src="{{logo}}" alt="">{{/logo}}
  <div class="school-name">{{school}}</div>
  <h1>{{title}}</h1>
  <p class="text">{{{text}}}</p>
  <div class="foot">
    <div>{{signatory}}<br>……………………</div><div><bdi>{{date}}</bdi></div>
    <div class="verify"><img class="qr" src="{{qr}}" alt=""><br><bdi>{{code}}</bdi><br>${if (ar) "امسح الرمز للتحقق" else "Scan to verify"}</div>
  </div>
</div>"""
            },
            """.frame { border: 6px double #0F6E56; padding: 12mm 18mm; height: 150mm; box-sizing: border-box; text-align: center; display: flex; flex-direction: column; align-items: center; }
.logo { height: 18mm; }
.school-name { font-size: 18pt; font-weight: 700; }
h1 { font-size: 30pt; margin: 6mm 0; color: #0F6E56; }
.text { font-size: 16pt; line-height: 2; flex: 1; }
.foot { display: flex; justify-content: space-between; align-items: flex-end; width: 100%; }
.verify { font-size: 8pt; }
.qr { width: 26mm; height: 26mm; }""",
            pageNumbers = false, landscape = true,
        ),
        DocumentKind.RECEIPT_A4 to KindInfo(
            LocalizedText("إيصال استلام A4", "Receipt, A4"), receipt, receiptSample, { receiptHtml(it, false) },
            LETTERHEAD_CSS + TABLE_CSS + ".total td { font-weight: 700; }\n.center { text-align: center; }\n.stamp { color: #B00020; font-size: 20pt; font-weight: 700; text-align: center; }", pageNumbers = false,
        ),
        DocumentKind.RECEIPT_80MM to KindInfo(
            LocalizedText("إيصال حراري 80 مم", "Receipt, 80 mm roll"), receipt, receiptSample, { receiptHtml(it, true) },
            "h1 { font-size: 11pt; text-align: center; margin: 2mm 0; }\n.center { text-align: center; }\n.stamp { font-size: 14pt; font-weight: 700; text-align: center; }\n" +
                "table.grid { width: 100%; border-collapse: collapse; }\ntable.grid td { border-top: 1px dashed #000; padding: 1mm 0; text-align: start; }\n.total td { font-weight: 700; font-size: 11pt; }",
            paperCss = "@page { size: 72mm 297mm; margin: 1mm 1.5mm; } html { font-size: 9pt; line-height: 1.4; }", pageNumbers = false,
        ),
        DocumentKind.ID_CARD to KindInfo(
            LocalizedText("بطاقة الطالب المطبوعة", "Printed student card"),
            listOf(
                f("branch", "الفرع", "Branch"), f("studentName", "اسم الطالب", "Student"), f("studentNameEn", "الاسم بالإنجليزية", "Name in English"), f("studentCode", "كود الطالب", "Student code"), f("className", "الفصل", "Class"),
                f("validUntil", "صالحة حتى", "Valid until"), f("photo", "الصورة (لخاصية src)", "Photo (for src)"), f("qr", "رمز QR للبطاقة (لخاصية src)", "Card QR (for src)"),
            ) + common,
            { ar -> person(ar) + mapOf("branch" to if (ar) "الفرع الرئيسي" else "Main branch", "studentNameEn" to "Ahmed Mohamed Ali", "className" to "1/A", "validUntil" to "2027-06-30", "photo" to null, "qr" to PIXEL) },
            { ar ->
                """<div class="card">
  <div class="band"><b>{{school}}</b><br>{{branch}}</div>
  <div class="row">
    {{#photo}}<img class="photo" src="{{photo}}" alt="">{{/photo}}{{^photo}}<div class="photo"></div>{{/photo}}
    <div class="who"><b>{{studentName}}</b><br>{{className}}<br><bdi>{{studentCode}}</bdi>{{#validUntil}}<br><small>${if (ar) "صالحة حتى" else "Valid until"} <bdi>{{validUntil}}</bdi></small>{{/validUntil}}</div>
    <img class="qr" src="{{qr}}" alt="">
  </div>
</div>"""
            },
            """.card { width: 85.6mm; height: 53.9mm; overflow: hidden; }
.band { background: #0F6E56; color: #fff; padding: 2mm 4mm; font-size: 8.5pt; }
.row { display: flex; gap: 3mm; padding: 3mm 4mm; align-items: flex-start; }
.photo { width: 18mm; height: 23mm; object-fit: cover; background: #eee; border: 1px solid #0F6E56; }
.who { flex: 1; font-size: 9pt; }
.qr { width: 22mm; height: 22mm; }""",
            paperCss = "@page { size: 85.6mm 54mm; margin: 0; } html { font-size: 9pt; line-height: 1.4; }", pageNumbers = false,
        ),
    )

    /** Why a kind has no template, for the kinds that do not. */
    val unsupported: Map<DocumentKind, LocalizedText> = mapOf(
        DocumentKind.BUBBLE_SHEET to LocalizedText("ورقة التظليل ثابتة لأن القارئ يعتمد على مواضع علاماتها", "Bubble sheets are fixed: the scanner relies on where their marks are"),
        DocumentKind.INVOICE to LocalizedText("النظام لا يطبع الفواتير، يطبع إيصالاتها", "The system prints receipts, not invoices"),
        DocumentKind.STATEMENT to LocalizedText("كشف الحساب يصدر من التقارير المالية", "Statements come from the finance reports"),
        DocumentKind.PAYSLIP to LocalizedText("النظام لا يطبع قسائم الرواتب", "The system does not print payslips"),
    )

    /** A 2 × 2 checkered GIF in place of a QR code in previews. */
    private const val PIXEL = "data:image/gif;base64,R0lGODdhAgACAIAAAAAAAP///ywAAAAAAgACAAACAkQKADs="
}
