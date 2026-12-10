package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.documents.RichDocHtml
import app.taallam.documents.TrustedHtml
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.RichDocs
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import org.apache.poi.xwpf.usermodel.ParagraphAlignment
import org.apache.poi.xwpf.usermodel.XWPFDocument
import org.apache.poi.xwpf.usermodel.XWPFParagraph
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import tools.jackson.databind.json.JsonMapper
import java.io.ByteArrayOutputStream
import java.math.BigDecimal
import java.security.MessageDigest
import java.text.Collator
import java.util.Base64
import java.util.Locale
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

enum class PrintDocument { EXAM, ANSWER_KEY, RUBRIC, BUBBLE_SHEETS, SEATING_PLAN, HALL_LIST }
enum class PrintFormat { PDF, DOCX }

data class PrintRequest(
    val document: PrintDocument,
    val format: PrintFormat = PrintFormat.PDF,
    /** Variant labels to print; all when empty. */
    val variants: List<String> = emptyList(),
    /** Classes whose students get bubble sheets or seats. */
    val classIds: List<UUID> = emptyList(),
    /** Exam halls, filled in this order. */
    val roomIds: List<UUID> = emptyList(),
    /** Seat classmates apart by taking students from each class in turn. */
    val mixClasses: Boolean = false,
    /** Bubble sheets without names (for students added later), per variant. */
    val blankSheets: Int = 0,
)

data class Seat(val roomId: UUID, val seatNo: Int, val studentId: UUID, val studentCode: String, val studentName: LocalizedText, val classId: UUID?, val className: LocalizedText?, val variant: String)

data class SeatingRoom(val roomId: UUID, val roomName: LocalizedText, val capacity: Int, val seats: List<Seat>)

data class SeatingPlan(val examId: UUID, val rooms: List<SeatingRoom>, val unseated: Int)

/**
 * QR on a bubble sheet (R13.2): `TB1.<base64url(json)>.<base64url(HMAC-SHA256)>` with the tenant, exam, variant and
 * student, so a scanned sheet is graded against the right key and cannot be forged for another exam.
 */
@Component
class SheetSigner(enc: FieldEncryptor, private val json: JsonMapper) {
    private val key = enc.derivedKey("bubble-sheet")
    private val b64 = Base64.getUrlEncoder().withoutPadding()

    data class Claims(val t: UUID, val e: UUID, val v: String, val s: UUID?)

    fun sign(c: Claims): String {
        val body = b64.encodeToString(json.writeValueAsBytes(c))
        return "TB1.$body.${b64.encodeToString(mac(body))}"
    }

    fun verify(payload: String): Claims {
        val parts = payload.trim().split('.')
        if (parts.size != 3 || parts[0] != "TB1") throw DomainException("invalid-sheet", "Not a Ta'allam answer sheet")
        val sig = runCatching { Base64.getUrlDecoder().decode(parts[2]) }.getOrNull()
        if (sig == null || !MessageDigest.isEqual(sig, mac(parts[1]))) throw DomainException("invalid-sheet", "The sheet signature is not valid")
        return json.readValue(Base64.getUrlDecoder().decode(parts[1]), Claims::class.java)
    }

    private fun mac(data: String) = Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(key, "HmacSHA256")) }.doFinal(data.toByteArray())
}

/** Everything a printout needs, resolved inside one transaction so rendering can run outside it. */
data class PrintBundle(
    val content: ExamContent,
    val variants: List<GeneratedVariant>,
    val schoolName: String,
    val branchName: String,
    val subjectName: LocalizedText,
    val gradeName: LocalizedText,
    val images: Map<UUID, String>,
    val seating: SeatingPlan?,
    val sheets: List<SheetTarget>,
)

data class SheetTarget(val variant: String, val student: Seat?)

@Service
class ExamPrinting(
    private val exams: ExamService,
    private val access: AssessmentAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val tenancy: TenancyApi,
    private val files: FilesApi,
    private val documents: DocumentsApi,
    private val templates: DocumentTemplatesApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val signer: SheetSigner,
    private val audit: AuditTrail,
) {
    /** Starts a print job (R13); the PDF or DOCX is stored as a generated file and linked from the job. */
    fun start(examId: UUID, r: PrintRequest): JobView {
        val bundle = tx.newTransaction { bundle(examId, r) }
        if (r.format == PrintFormat.PDF && !documents.available) throw app.taallam.documents.RendererUnavailableException()
        if (r.format == PrintFormat.DOCX && r.document !in setOf(PrintDocument.EXAM, PrintDocument.ANSWER_KEY, PrintDocument.HALL_LIST)) {
            throw DomainException("format-unsupported", "Word export is available for the exam paper, answer key and hall list")
        }
        audit.record("exam.print", "Exam", examId, after = mapOf("document" to r.document.name, "format" to r.format.name))
        return jobs.start("assessment.print") { progress ->
            progress.update(10)
            val title = bundle.content.exam.title.ar
            val (bytes, mime, ext) = when (r.format) {
                PrintFormat.PDF -> Triple(documents.renderPdf(tx.newTransaction { html(bundle, r) }), "application/pdf", "pdf")
                PrintFormat.DOCX -> Triple(docx(bundle, r), "application/vnd.openxmlformats-officedocument.wordprocessingml.document", "docx")
            }
            progress.update(90)
            val name = "${title.take(60)} - ${r.document.name.lowercase().replace('_', '-')}.$ext"
            val stored = tx.newTransaction { files.store(name, mime, FilePurpose.GENERATED, bytes) }
            JobOutcome(resultFileId = stored.id, result = mapOf("pages" to null, "document" to r.document.name))
        }
    }

    /** The seating plan as data, for previewing before printing. */
    fun seating(examId: UUID, r: PrintRequest): SeatingPlan = tx.newTransaction {
        val e = exams.loadVisible(examId)
        if (!exams.canPrint(e)) throw DomainException("print-not-allowed", "This exam cannot be printed yet")
        seat(e, r, exams.storedOrGenerated(exams.content(e)).map { it.label })
    }

    // ─────────────── data ───────────────

    internal fun bundle(examId: UUID, r: PrintRequest): PrintBundle {
        val e = exams.loadVisible(examId)
        if (!exams.canPrint(e)) throw DomainException("print-not-allowed", "This exam cannot be printed yet")
        val content = exams.content(e)
        if (content.questions.isEmpty()) throw DomainException("exam-empty", "The exam has no questions")
        val all = exams.storedOrGenerated(content)
        val chosen = if (r.variants.isEmpty()) all else all.filter { it.label in r.variants }.also {
            if (it.size != r.variants.toSet().size) throw DomainException("invalid-variant", "Unknown variant label")
        }
        val tenant = tenancy.tenantInfo(TaallamContext.require().requireTenant())
        val branch = tenancy.branches().firstOrNull { it.id == e.branchId }
        val seating = if (r.document in setOf(PrintDocument.SEATING_PLAN, PrintDocument.HALL_LIST) || (r.document == PrintDocument.BUBBLE_SHEETS && r.roomIds.isNotEmpty())) {
            seat(e, r, all.map { it.label })
        } else null
        val sheets = if (r.document == PrintDocument.BUBBLE_SHEETS) sheetTargets(e, r, chosen.map { it.label }, seating) else emptyList()
        return PrintBundle(
            content, chosen, tenant?.name?.ar.orEmpty(), branch?.name?.ar.orEmpty(),
            academic.subject(e.subjectId)?.name ?: LocalizedText("", null), academic.gradeNode(e.gradeNodeId)?.name ?: LocalizedText("", null),
            images(content), seating, sheets,
        )
    }

    private fun images(content: ExamContent): Map<UUID, String> {
        val ids = content.versions.values.flatMap { v -> RichDocs.fileIds(v.stem) + v.options.flatMap { RichDocs.fileIds(it.body) } }.toSet() +
            content.sections.flatMap { RichDocs.fileIds(it.instructions) } + RichDocs.fileIds(content.exam.instructions)
        if (ids.isEmpty()) return emptyMap()
        val infos = files.infos(ids)
        return infos.filterValues { it.mime.startsWith("image/") && (it.size ?: 0) <= 5_000_000 }.mapNotNull { (id, info) ->
            runCatching { files.open(id).use { it.readBytes() } }.getOrNull()?.let { id to "data:${info.mime};base64,${Base64.getEncoder().encodeToString(it)}" }
        }.toMap()
    }

    private fun students(classIds: List<UUID>): List<Seat> {
        if (classIds.isEmpty()) throw DomainException("classes-required", "Choose the classes sitting the exam")
        val classes = academic.classes(classIds)
        classIds.forEach { if (it !in classes) throw DomainException("invalid-class", "Unknown class") }
        val rosters = people.rosters(classIds, access.today())
        val summaries = people.studentSummaries(rosters.values.flatten().distinct()).associateBy { it.id }
        val collator = Collator.getInstance(Locale.forLanguageTag("ar")).apply { strength = Collator.PRIMARY }
        return classIds.flatMap { cid ->
            rosters[cid].orEmpty().mapNotNull { summaries[it] }.sortedWith { a, b -> collator.compare(a.fullName.ar, b.fullName.ar) }
                .map { s -> Seat(UUID(0, 0), 0, s.id, s.studentCode, s.fullName, cid, classes[cid]?.name, "") }
        }
    }

    internal fun seat(e: Exam, r: PrintRequest, labels: List<String>): SeatingPlan {
        if (r.roomIds.isEmpty()) throw DomainException("rooms-required", "Choose the exam halls")
        val rooms = academic.rooms(r.roomIds)
        r.roomIds.forEach { id ->
            val room = rooms[id] ?: throw DomainException("invalid-room", "Unknown hall")
            if (room.branchId != e.branchId) throw DomainException("invalid-room", "The hall is in another branch")
            if ((room.capacity ?: 0) <= 0) throw DomainException("room-capacity-missing", "Set the hall's capacity first", mapOf("roomId" to id))
        }
        val list = students(r.classIds).let { all ->
            if (!r.mixClasses) all
            else {
                val queues = all.groupBy { it.classId }.values.map { ArrayDeque(it) }
                buildList { while (queues.any { it.isNotEmpty() }) queues.forEach { q -> q.removeFirstOrNull()?.let(::add) } }
            }
        }
        val capacity = r.roomIds.sumOf { rooms.getValue(it).capacity ?: 0 }
        if (capacity < list.size) throw DomainException("not-enough-seats", "The halls seat $capacity of ${list.size} students", mapOf("capacity" to capacity, "students" to list.size))
        val it = list.iterator()
        var n = 0
        val plan = r.roomIds.map { id ->
            val room = rooms.getValue(id)
            val seats = ArrayList<Seat>()
            for (seatNo in 1..(room.capacity ?: 0)) {
                if (!it.hasNext()) break
                val s = it.next()
                seats += s.copy(roomId = id, seatNo = seatNo, variant = labels[n++ % labels.size])
            }
            SeatingRoom(id, room.name, room.capacity ?: 0, seats)
        }
        return SeatingPlan(e.id, plan.filter { it.seats.isNotEmpty() }, 0)
    }

    private fun sheetTargets(e: Exam, r: PrintRequest, labels: List<String>, seating: SeatingPlan?): List<SheetTarget> {
        if (r.blankSheets !in 0..500) throw DomainException("invalid-request", "Up to 500 blank sheets")
        val named = when {
            seating != null -> seating.rooms.flatMap { it.seats }.filter { it.variant in labels }.map { SheetTarget(it.variant, it) }
            r.classIds.isNotEmpty() -> students(r.classIds).mapIndexed { i, s -> SheetTarget(labels[i % labels.size], s) }
            else -> emptyList()
        }
        val blank = labels.flatMap { l -> List(r.blankSheets) { SheetTarget(l, null) } }
        if (named.isEmpty() && blank.isEmpty()) throw DomainException("classes-required", "Choose classes, or ask for blank sheets")
        if (named.size + blank.size > 3000) throw DomainException("invalid-request", "At most 3000 sheets per print")
        return named + blank
    }

    // ─────────────── HTML ───────────────

    internal fun html(b: PrintBundle, r: PrintRequest): String {
        val e = b.content.exam
        val lang = e.lang
        val t = Texts(lang)
        return when (r.document) {
            PrintDocument.EXAM -> laidOut(DocumentKind.EXAM, b, b.variants.map { examPaper(b, it, t) }, EXAM_CSS + draftCss(e, t))
            PrintDocument.ANSWER_KEY -> laidOut(DocumentKind.ANSWER_KEY, b, b.variants.map { answerKey(b, it, t) }, EXAM_CSS + draftCss(e, t))
            PrintDocument.RUBRIC -> laidOut(DocumentKind.RUBRIC, b, listOf(rubric(b, t)), EXAM_CSS)
            PrintDocument.BUBBLE_SHEETS -> documents.page(e.title.ar, lang, b.sheets.joinToString("") { bubbleSheet(b, it, t) }, SHEET_CSS, pageNumbers = false)
            PrintDocument.SEATING_PLAN -> laidOut(DocumentKind.SEATING_PLAN, b, seatingPlan(b, t), EXAM_CSS + SEATING_CSS, landscape = true)
            PrintDocument.HALL_LIST -> laidOut(DocumentKind.HALL_LIST, b, hallLists(b, t), EXAM_CSS)
        }
    }

    /** One copy of a document: its heading and the rest, so an institution's template can place each. */
    private class Paper(val header: String, val content: String, val variant: String? = null) {
        val html get() = "<div class=\"paper\">$header$content</div>"
    }

    /** The institution's template for this paper when it has one, else the built-in page. */
    private fun laidOut(kind: DocumentKind, b: PrintBundle, papers: List<Paper>, css: String, landscape: Boolean = false): String {
        val e = b.content.exam
        fun pick(l: LocalizedText?) = if (e.lang == "en") l?.en ?: l?.ar else l?.ar
        val common = mapOf(
            "title" to pick(e.title), "subject" to pick(b.subjectName), "grade" to pick(b.gradeName), "term" to pick(e.termLabel), "branch" to b.branchName,
            "durationMin" to e.durationMin, "totalMarks" to num(e.totalMarks), "heldOn" to e.heldOn,
        )
        return templates.page(
            kind, e.title.ar, e.lang, BuiltInPage(papers.joinToString("") { it.html }, css, landscape = landscape),
            papers.map { common + mapOf("variant" to it.variant, "header" to TrustedHtml(it.header), "content" to TrustedHtml("<div class=\"paper\">${it.content}</div>")) },
        )
    }

    private fun text(l: LocalizedText?, lang: String) = Html.esc(if (lang == "en") l?.en ?: l?.ar else l?.ar)

    private fun header(b: PrintBundle, t: Texts, variant: String?, extra: String = ""): String {
        val e = b.content.exam
        return """<table class="head"><tr>
<td class="h-school">${Html.esc(b.schoolName)}<br>${Html.esc(b.branchName)}${e.termLabel?.let { "<br>" + text(it, e.lang) } ?: ""}</td>
<td class="h-title"><div class="title">${text(e.title, e.lang)}</div>${t.subject}: ${text(b.subjectName, e.lang)} — ${t.grade}: ${text(b.gradeName, e.lang)}$extra</td>
<td class="h-meta">${t.duration}: ${e.durationMin} ${t.minutes}<br>${t.total}: ${num(e.totalMarks)} ${t.marks}${e.heldOn?.let { "<br>${t.date}: $it" } ?: ""}${variant?.let { "<br><b>${t.variant} $it</b>" } ?: ""}</td>
</tr></table>"""
    }

    private fun examPaper(b: PrintBundle, v: GeneratedVariant, t: Texts): Paper {
        val c = b.content
        val e = c.exam
        val eqById = c.questions.associateBy { it.id }
        val label = if (b.variants.size > 1 || e.variantCount > 1) v.label else null
        val sb = StringBuilder()
        sb.append("<table class=\"student\"><tr><td>${t.name}: ……………………………………………</td><td>${t.klass}: ……………</td><td>${t.seat}: ……………</td></tr></table>")
        e.instructions?.let { sb.append("<div class=\"instructions\">").append(RichDocHtml.render(it, b.images::get)).append("</div>") }
        val sectionOf = c.questions.associate { it.id to it.sectionId }
        val bySection = v.questions.groupBy { sectionOf[it.examQuestionId] }
        c.sections.forEach { s ->
            val qs = bySection[s.id].orEmpty()
            if (qs.isEmpty()) return@forEach
            val marks = qs.fold(BigDecimal.ZERO) { a, q -> a + eqById.getValue(q.examQuestionId).marks }
            sb.append("<section><h2>${text(s.title, e.lang)} <span class=\"sec-marks\">(${num(marks)} ${t.marks})</span></h2>")
            s.instructions?.let { sb.append("<div class=\"instructions\">").append(RichDocHtml.render(it, b.images::get)).append("</div>") }
            qs.forEach { vq -> sb.append(question(b, eqById.getValue(vq.examQuestionId), vq, t)) }
            sb.append("</section>")
        }
        sb.append("<p class=\"end\">${t.end}</p>")
        return Paper(header(b, t, label), sb.toString(), label)
    }

    private fun question(b: PrintBundle, eq: ExamQuestion, vq: VariantQuestion, t: Texts): String {
        val v = b.content.versions.getValue(eq.questionVersionId)
        val sb = StringBuilder("<div class=\"q\" data-q=\"${vq.number}\">")
        sb.append("<div class=\"q-head\"><span class=\"q-num\">${vq.number}.</span><div class=\"q-stem\">")
            .append(RichDocHtml.render(v.stem, b.images::get))
            .append("</div><span class=\"q-marks\">(${num(eq.marks)})</span></div>")
        val spec = v.answerSpec.orEmpty()
        when (v.type) {
            QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> {
                sb.append("<ol class=\"opts\">")
                vq.options.forEachIndexed { i, orig ->
                    sb.append("<li><span class=\"letter\">${t.letter(i)})</span> ").append(RichDocHtml.inline(v.options[orig].body, b.images::get)).append("</li>")
                }
                sb.append("</ol>")
            }
            QuestionType.TRUE_FALSE -> sb.append("<div class=\"tf\">(&nbsp;&nbsp;&nbsp;&nbsp;)</div>")
            QuestionType.MATCHING -> {
                val pairs = (spec["pairs"] as? List<*>).orEmpty().map { it as Map<*, *> }
                sb.append("<table class=\"match\"><tr><th>${t.colA}</th><th></th><th>${t.colB}</th></tr>")
                pairs.indices.forEach { i ->
                    val right = pairs[vq.items[i]]["right"] as? String
                    sb.append("<tr><td>${i + 1}. ${Html.esc(pairs[i]["left"] as? String)}</td><td class=\"ans-cell\">(&nbsp;&nbsp;&nbsp;&nbsp;)</td><td>${t.letter(i)}) ${Html.esc(right)}</td></tr>")
                }
                sb.append("</table>")
            }
            QuestionType.ORDERING -> {
                val items = (spec["items"] as? List<*>).orEmpty().map { it as String }
                sb.append("<ol class=\"order\">")
                vq.items.forEachIndexed { i, orig -> sb.append("<li><span class=\"box\"></span> ${t.letter(i)}) ${Html.esc(items[orig])}</li>") }
                sb.append("</ol>")
            }
            QuestionType.FILL_BLANK -> Unit
            QuestionType.NUMERIC, QuestionType.SHORT_ANSWER -> sb.append(lines(eq.answerLines ?: 1))
            QuestionType.ESSAY -> sb.append(lines(eq.answerLines ?: (eq.marks.toInt() * 2).coerceIn(4, 30)))
        }
        sb.append("</div>")
        return sb.toString()
    }

    private fun lines(n: Int) = if (n <= 0) "" else "<div class=\"lines\" style=\"height:${n * 9}mm\"></div>"

    private fun answerKey(b: PrintBundle, v: GeneratedVariant, t: Texts): Paper {
        val c = b.content
        val sb = StringBuilder()
        sb.append("<table class=\"key\"><tr><th>${t.number}</th><th>${t.answer}</th><th>${t.marks}</th></tr>")
        v.key.forEach { k ->
            val version = c.versions.getValue(c.questions.first { it.id == k.examQuestionId }.questionVersionId)
            sb.append("<tr><td>${k.number}</td><td>${Html.esc(answerText(k, version, t))}</td><td>${num(k.marks)}</td></tr>")
        }
        sb.append("</table>")
        return Paper(header(b, t, v.label, "<br><b>${t.answerKey}</b>"), sb.toString(), v.label)
    }

    internal fun answerText(k: KeyEntry, v: QuestionVersion, t: Texts): String {
        val a = k.answer.orEmpty()
        return when (k.type) {
            QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> k.correct.joinToString(t.listSep) { t.letter(it) }
            QuestionType.TRUE_FALSE -> if (a["value"] == true) t.trueWord else t.falseWord
            QuestionType.NUMERIC -> buildString {
                append(a["value"])
                (a["tolerance"] as? Number)?.takeIf { it.toDouble() > 0 }?.let { append(" ± ").append(it) }
                (a["unit"] as? String)?.let { append(' ').append(it) }
            }
            QuestionType.FILL_BLANK -> (a["blanks"] as? List<*>).orEmpty().joinToString(" | ") { (it as? List<*>).orEmpty().joinToString(" / ") }
            QuestionType.SHORT_ANSWER -> (a["accepted"] as? List<*>).orEmpty().joinToString(" / ").ifEmpty { t.manual }
            QuestionType.MATCHING -> k.sequence.mapIndexed { left, letter -> "${left + 1} ← ${t.letter(letter)}" }.joinToString(t.listSep)
            QuestionType.ORDERING -> k.sequence.joinToString(t.listSep) { t.letter(it) }
            QuestionType.ESSAY -> if (v.rubric != null) t.seeRubric else t.manual
        }
    }

    private fun rubric(b: PrintBundle, t: Texts): Paper {
        val c = b.content
        val first = b.variants.firstOrNull() ?: return Paper("", "")
        val sb = StringBuilder()
        var any = false
        first.questions.forEach { vq ->
            val eq = c.questions.first { it.id == vq.examQuestionId }
            val v = c.versions.getValue(eq.questionVersionId)
            if (v.type !in setOf(QuestionType.ESSAY, QuestionType.SHORT_ANSWER)) return@forEach
            any = true
            sb.append("<div class=\"q\"><div class=\"q-head\"><span class=\"q-num\">${vq.number}.</span><div class=\"q-stem\">")
                .append(RichDocHtml.render(v.stem, b.images::get)).append("</div><span class=\"q-marks\">(${num(eq.marks)})</span></div>")
            val criteria = (v.rubric?.get("criteria") as? List<*>).orEmpty().mapNotNull { it as? Map<*, *> }
            if (criteria.isEmpty()) sb.append("<p>${t.noRubric}</p>")
            else {
                // Criteria marks are scaled when the exam gives the question other marks than its default.
                val scale = eq.marks.toDouble() / v.defaultMarks.toDouble()
                sb.append("<table class=\"key\"><tr><th>${t.criterion}</th><th>${t.description}</th><th>${t.marks}</th></tr>")
                criteria.forEach { cr ->
                    val m = (cr["marks"] as? Number)?.toDouble()?.times(scale) ?: 0.0
                    sb.append("<tr><td>${Html.esc(cr["title"] as? String)}</td><td>${Html.esc(cr["description"] as? String)}</td><td>${num(BigDecimal.valueOf(m))}</td></tr>")
                }
                sb.append("</table>")
            }
            sb.append("</div>")
        }
        if (!any) sb.append("<p>${t.noEssays}</p>")
        return Paper(header(b, t, null, "<br><b>${t.rubric}</b>"), sb.toString())
    }

    private fun bubbleSheet(b: PrintBundle, s: SheetTarget, t: Texts): String {
        val c = b.content
        val e = c.exam
        val variant = b.variants.first { it.label == s.variant }
        val versions = c.questions.associate { it.id to c.versions.getValue(it.questionVersionId) }
        val qr = qrDataUri(signer.sign(SheetSigner.Claims(e.tenantId!!, e.id, s.variant, s.student?.studentId)))
        val sb = StringBuilder("<div class=\"sheet\">")
        sb.append("<div class=\"mark tl\"></div><div class=\"mark tr\"></div><div class=\"mark bl\"></div><div class=\"mark br\"></div>")
        sb.append("<img class=\"qr\" src=\"$qr\" alt=\"\">")
        sb.append("<div class=\"sheet-head\"><div class=\"title\">${text(e.title, e.lang)}</div>")
        sb.append("<div>${Html.esc(b.schoolName)} — ${text(b.subjectName, e.lang)}</div>")
        val st = s.student
        sb.append("<div>${t.name}: ${st?.let { text(it.studentName, e.lang) } ?: "……………………………………"}</div>")
        sb.append("<div>${t.code}: <span dir=\"ltr\">${st?.let { Html.esc(it.studentCode) } ?: "……………"}</span> — ${t.klass}: ${st?.className?.let { text(it, e.lang) } ?: "……"}${st?.takeIf { it.seatNo > 0 }?.let { " — ${t.seat}: ${it.seatNo}" } ?: ""}</div>")
        sb.append("<div class=\"variant\">${t.variant} ${s.variant}</div></div>")
        sb.append("<div class=\"grid\">")
        variant.questions.forEach { vq ->
            val v = versions.getValue(vq.examQuestionId)
            val choices = when (v.type) {
                QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> vq.options.indices.map { t.letter(it) }
                QuestionType.TRUE_FALSE -> listOf(t.trueShort, t.falseShort)
                else -> return@forEach
            }
            sb.append("<div class=\"row\"><span class=\"rn\">${vq.number}</span>")
            choices.forEach { sb.append("<span class=\"bubble\">$it</span>") }
            sb.append("</div>")
        }
        sb.append("</div><div class=\"sheet-foot\">${t.sheetHint}</div></div>")
        return sb.toString()
    }

    /** Whole-pixel modules (8 px each) with a 4-module quiet zone, so the printed code stays sharp for scanners. */
    private fun qrDataUri(payload: String): String {
        val matrix = QRCodeWriter().encode(payload, BarcodeFormat.QR_CODE, 0, 0, mapOf(EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M, EncodeHintType.MARGIN to 4))
        val scale = 8
        val img = java.awt.image.BufferedImage(matrix.width * scale, matrix.height * scale, java.awt.image.BufferedImage.TYPE_BYTE_BINARY)
        val g = img.createGraphics()
        g.color = java.awt.Color.WHITE
        g.fillRect(0, 0, img.width, img.height)
        g.color = java.awt.Color.BLACK
        for (x in 0 until matrix.width) for (y in 0 until matrix.height) if (matrix.get(x, y)) g.fillRect(x * scale, y * scale, scale, scale)
        g.dispose()
        val out = ByteArrayOutputStream()
        javax.imageio.ImageIO.write(img, "png", out)
        return "data:image/png;base64," + Base64.getEncoder().encodeToString(out.toByteArray())
    }

    private fun seatingPlan(b: PrintBundle, t: Texts): List<Paper> {
        val plan = b.seating ?: return emptyList()
        val e = b.content.exam
        return plan.rooms.map { room ->
            val cells = room.seats.joinToString("") { s ->
                "<div class=\"seat\"><div class=\"seat-no\">${s.seatNo}</div><div>${text(s.studentName, e.lang)}</div><div class=\"small\">${text(s.className, e.lang)} — ${t.variant} ${s.variant}</div></div>"
            }
            Paper(header(b, t, null, "<br><b>${t.seatingPlan}: ${text(room.roomName, e.lang)}</b>"), "<div class=\"seats\">$cells</div>")
        }
    }

    private fun hallLists(b: PrintBundle, t: Texts): List<Paper> {
        val plan = b.seating ?: return emptyList()
        val e = b.content.exam
        return plan.rooms.map { room ->
            val rows = room.seats.joinToString("") { s ->
                "<tr><td>${s.seatNo}</td><td dir=\"ltr\">${Html.esc(s.studentCode)}</td><td>${text(s.studentName, e.lang)}</td><td>${text(s.className, e.lang)}</td><td>${s.variant}</td><td class=\"sign\"></td></tr>"
            }
            Paper(
                header(b, t, null, "<br><b>${t.hallList}: ${text(room.roomName, e.lang)} (${room.seats.size})</b>"),
                "<table class=\"key\"><tr><th>${t.seat}</th><th>${t.code}</th><th>${t.name}</th><th>${t.klass}</th><th>${t.variant}</th><th>${t.signature}</th></tr>$rows</table>" +
                "<p class=\"invigilator\">${t.invigilator}: ……………………………… ${t.signature}: ………………</p>",
            )
        }
    }

    private fun draftCss(e: Exam, t: Texts) = if (e.status == ExamStatus.APPROVED) "" else
        """body::before { content: "${t.draft}"; position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 72pt; color: rgba(0,0,0,0.08); transform: rotate(-30deg); z-index: 0; }"""

    // ─────────────── DOCX ───────────────

    internal fun docx(b: PrintBundle, r: PrintRequest): ByteArray {
        val e = b.content.exam
        val t = Texts(e.lang)
        val rtl = e.lang == "ar"
        XWPFDocument().use { doc ->
            fun para(text: String, bold: Boolean = false, size: Int = 12, center: Boolean = false, pageBreak: Boolean = false): XWPFParagraph {
                val p = doc.createParagraph()
                if (rtl) (p.getCTPPr() ?: p.getCTP().addNewPPr()).addNewBidi()
                p.setAlignment(if (center) ParagraphAlignment.CENTER else if (rtl) ParagraphAlignment.RIGHT else ParagraphAlignment.LEFT)
                if (pageBreak) p.setPageBreak(true)
                val run = p.createRun()
                if (rtl) (run.getCTR().getRPr() ?: run.getCTR().addNewRPr()).addNewRtl()
                run.setBold(bold)
                run.setFontSize(size)
                run.setFontFamily("Arial")
                run.setText(text)
                return p
            }
            fun table(headers: List<String>, rows: List<List<String>>) {
                val tbl = doc.createTable(rows.size + 1, headers.size)
                if (rtl) (tbl.getCTTbl().getTblPr() ?: tbl.getCTTbl().addNewTblPr()).addNewBidiVisual()
                headers.forEachIndexed { i, h -> tbl.getRow(0).getCell(i).setText(h) }
                rows.forEachIndexed { ri, row -> row.forEachIndexed { ci, v -> tbl.getRow(ri + 1).getCell(ci).setText(v) } }
            }
            fun headerBlock(variant: String?, subtitle: String?) {
                para(b.schoolName + (b.branchName.takeIf { it.isNotBlank() }?.let { " — $it" } ?: ""), bold = true, center = true)
                para(e.title.ar.let { if (e.lang == "en") e.title.en ?: it else it }, bold = true, size = 15, center = true)
                para("${t.subject}: ${plain(b.subjectName, e.lang)} — ${t.grade}: ${plain(b.gradeName, e.lang)} — ${t.duration}: ${e.durationMin} ${t.minutes} — ${t.total}: ${num(e.totalMarks)} ${t.marks}", center = true)
                variant?.let { para("${t.variant} $it", bold = true, center = true) }
                subtitle?.let { para(it, bold = true, center = true) }
            }
            var first = true
            when (r.document) {
                PrintDocument.EXAM -> b.variants.forEach { v ->
                    if (!first) para("", pageBreak = true)
                    first = false
                    headerBlock(if (e.variantCount > 1) v.label else null, null)
                    para("${t.name}: ………………………………   ${t.klass}: ………   ${t.seat}: ………")
                    e.instructions?.let { para(RichDocs.plainText(it)) }
                    val eqById = b.content.questions.associateBy { it.id }
                    val sectionOf = b.content.questions.associate { it.id to it.sectionId }
                    val bySection = v.questions.groupBy { sectionOf[it.examQuestionId] }
                    b.content.sections.forEach { s ->
                        val qs = bySection[s.id].orEmpty()
                        if (qs.isEmpty()) return@forEach
                        para(plain(s.title, e.lang), bold = true, size = 13)
                        qs.forEach { vq ->
                            val eq = eqById.getValue(vq.examQuestionId)
                            val ver = b.content.versions.getValue(eq.questionVersionId)
                            para("${vq.number}. ${docText(ver.stem)} (${num(eq.marks)})")
                            val spec = ver.answerSpec.orEmpty()
                            when (ver.type) {
                                QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE ->
                                    vq.options.forEachIndexed { i, orig -> para("    ${t.letter(i)}) ${docText(ver.options[orig].body)}") }
                                QuestionType.TRUE_FALSE -> para("    (      )")
                                QuestionType.MATCHING -> {
                                    val pairs = (spec["pairs"] as? List<*>).orEmpty().map { it as Map<*, *> }
                                    table(listOf(t.colA, "", t.colB), pairs.indices.map { i ->
                                        listOf("${i + 1}. ${pairs[i]["left"]}", "(    )", "${t.letter(i)}) ${pairs[vq.items[i]]["right"]}")
                                    })
                                }
                                QuestionType.ORDERING -> {
                                    val items = (spec["items"] as? List<*>).orEmpty().map { it as String }
                                    vq.items.forEachIndexed { i, orig -> para("    [   ] ${t.letter(i)}) ${items[orig]}") }
                                }
                                QuestionType.FILL_BLANK -> Unit
                                QuestionType.NUMERIC, QuestionType.SHORT_ANSWER, QuestionType.ESSAY -> {
                                    val n = eq.answerLines ?: if (ver.type == QuestionType.ESSAY) (eq.marks.toInt() * 2).coerceIn(4, 30) else 1
                                    repeat(n) { para("……………………………………………………………………………………………………") }
                                }
                            }
                        }
                    }
                }
                PrintDocument.ANSWER_KEY -> b.variants.forEach { v ->
                    if (!first) para("", pageBreak = true)
                    first = false
                    headerBlock(v.label, t.answerKey)
                    table(listOf(t.number, t.answer, t.marks), v.key.map { k ->
                        val ver = b.content.versions.getValue(b.content.questions.first { it.id == k.examQuestionId }.questionVersionId)
                        listOf(k.number.toString(), answerText(k, ver, t), num(k.marks))
                    })
                }
                PrintDocument.HALL_LIST -> b.seating?.rooms?.forEach { room ->
                    if (!first) para("", pageBreak = true)
                    first = false
                    headerBlock(null, "${t.hallList}: ${plain(room.roomName, e.lang)} (${room.seats.size})")
                    table(listOf(t.seat, t.code, t.name, t.klass, t.variant, t.signature), room.seats.map { s ->
                        listOf(s.seatNo.toString(), s.studentCode, plain(s.studentName, e.lang), plain(s.className, e.lang), s.variant, "")
                    })
                }
                else -> throw DomainException("format-unsupported", "Word export is not available for this document")
            }
            val out = ByteArrayOutputStream()
            doc.write(out)
            return out.toByteArray()
        }
    }

    private fun plain(l: LocalizedText?, lang: String) = (if (lang == "en") l?.en ?: l?.ar else l?.ar).orEmpty()

    /** Plain text with equations as their LaTeX between \( \), since Word has no KaTeX. */
    private fun docText(doc: Map<String, Any?>?): String {
        val sb = StringBuilder()
        fun walk(n: Any?) {
            val m = n as? Map<*, *> ?: return
            when (m["type"]) {
                "text" -> sb.append(m["text"] as? String ?: "")
                "mathInline", "mathBlock" -> sb.append(" \\(").append((m["attrs"] as? Map<*, *>)?.get("latex") as? String ?: "").append("\\) ")
                "hardBreak" -> sb.append(' ')
                "paragraph" -> { if (sb.isNotEmpty()) sb.append(' '); (m["content"] as? List<*>)?.forEach(::walk) }
                else -> (m["content"] as? List<*>)?.forEach(::walk)
            }
        }
        walk(doc)
        return sb.toString().trim()
    }

    companion object {
        fun num(v: BigDecimal): String = v.stripTrailingZeros().toPlainString()

        val EXAM_CSS = """
.paper { break-after: page; position: relative; z-index: 1; }
.paper:last-child { break-after: auto; }
table.head { width: 100%; border-collapse: collapse; border: 1.5px solid #000; margin-bottom: 6pt; }
table.head td { padding: 4pt 6pt; vertical-align: middle; font-size: 10.5pt; }
.h-title { text-align: center; } .h-title .title { font-size: 15pt; font-weight: bold; }
.h-meta { text-align: end; white-space: nowrap; }
table.student { width: 100%; margin: 4pt 0 8pt; } table.student td { padding: 2pt 0; }
.instructions { border: 1px dashed #777; padding: 4pt 8pt; margin-bottom: 8pt; font-size: 10.5pt; }
section h2 { font-size: 12.5pt; margin: 10pt 0 4pt; border-bottom: 1px solid #000; break-after: avoid; }
.sec-marks { font-weight: normal; font-size: 10.5pt; }
.q { break-inside: avoid; margin: 0 0 8pt; }
.q-head { display: flex; gap: 6pt; align-items: baseline; }
.q-num { font-weight: bold; min-width: 18pt; } .q-stem { flex: 1; } .q-marks { font-size: 9.5pt; white-space: nowrap; }
ol.opts { list-style: none; margin: 3pt 0 0; padding-inline-start: 24pt; display: flex; flex-wrap: wrap; gap: 3pt 18pt; }
ol.opts li { min-width: 40%; } .letter { font-weight: bold; }
.tf { text-align: end; font-weight: bold; }
table.match { border-collapse: collapse; margin-inline-start: 24pt; } table.match td, table.match th { padding: 2pt 8pt; } .ans-cell { white-space: nowrap; }
ol.order { list-style: none; padding-inline-start: 24pt; margin: 3pt 0; } .box { display: inline-block; width: 14pt; height: 14pt; border: 1px solid #000; vertical-align: middle; }
.lines { margin: 3pt 24pt 0; background: repeating-linear-gradient(to bottom, transparent 0, transparent 8.6mm, #999 8.6mm, #999 9mm); }
.end { text-align: center; margin-top: 12pt; font-weight: bold; }
table.key { width: 100%; border-collapse: collapse; } table.key td, table.key th { border: 1px solid #000; padding: 3pt 6pt; text-align: start; }
table.key tr { break-inside: avoid; } td.sign { width: 30mm; }
.invigilator { margin-top: 16pt; }
"""

        val SEATING_CSS = """
.seats { display: grid; grid-template-columns: repeat(6, 1fr); gap: 4pt; }
.seat { border: 1px solid #000; padding: 4pt; text-align: center; break-inside: avoid; font-size: 9.5pt; }
.seat-no { font-size: 16pt; font-weight: bold; } .small { font-size: 8.5pt; }
"""

        /** A4 with no page margin: the four corner marks sit at fixed positions for the scanner. */
        val SHEET_CSS = """
@page { margin: 0; }
.sheet { position: relative; width: 210mm; height: 297mm; box-sizing: border-box; padding: 20mm 18mm; break-after: page; overflow: hidden; }
.sheet:last-child { break-after: auto; }
.mark { position: absolute; width: 7mm; height: 7mm; background: #000; }
.mark.tl { top: 8mm; left: 8mm; } .mark.tr { top: 8mm; right: 8mm; } .mark.bl { bottom: 8mm; left: 8mm; } .mark.br { bottom: 8mm; right: 8mm; }
.qr { position: absolute; top: 16mm; inset-inline-end: 16mm; width: 36mm; height: 36mm; image-rendering: pixelated; }
.sheet-head { margin-inline-end: 36mm; min-height: 32mm; font-size: 11pt; }
.sheet-head .title { font-size: 14pt; font-weight: bold; } .sheet-head .variant { font-size: 13pt; font-weight: bold; margin-top: 2pt; }
.grid { columns: 3; column-gap: 8mm; margin-top: 6mm; }
.row { display: flex; align-items: center; gap: 2.2mm; height: 7.5mm; break-inside: avoid; }
.rn { width: 8mm; text-align: center; font-weight: bold; font-size: 10pt; }
.bubble { display: inline-flex; align-items: center; justify-content: center; width: 5.6mm; height: 5.6mm; border: 1.2px solid #000; border-radius: 50%; font-size: 7.5pt; }
.sheet-foot { position: absolute; bottom: 18mm; left: 18mm; right: 18mm; font-size: 9pt; text-align: center; }
"""
    }
}

/** Fixed printed wording in the exam's language. */
class Texts(lang: String) {
    private val ar = lang != "en"
    val subject = if (ar) "المادة" else "Subject"
    val grade = if (ar) "الصف" else "Grade"
    val duration = if (ar) "الزمن" else "Time"
    val minutes = if (ar) "دقيقة" else "minutes"
    val total = if (ar) "الدرجة الكلية" else "Total"
    val marks = if (ar) "درجة" else "marks"
    val date = if (ar) "التاريخ" else "Date"
    val variant = if (ar) "النموذج" else "Version"
    val name = if (ar) "الاسم" else "Name"
    val klass = if (ar) "الفصل" else "Class"
    val seat = if (ar) "رقم الجلوس" else "Seat"
    val code = if (ar) "الكود" else "Code"
    val end = if (ar) "انتهت الأسئلة — مع تمنياتنا بالتوفيق" else "End of questions — good luck"
    val colA = if (ar) "العمود (أ)" else "Column A"
    val colB = if (ar) "العمود (ب)" else "Column B"
    val answerKey = if (ar) "نموذج الإجابة" else "Answer key"
    val number = if (ar) "السؤال" else "No."
    val answer = if (ar) "الإجابة" else "Answer"
    val trueWord = if (ar) "صح" else "True"
    val falseWord = if (ar) "خطأ" else "False"
    val trueShort = if (ar) "ص" else "T"
    val falseShort = if (ar) "خ" else "F"
    val manual = if (ar) "يُصحَّح يدويًا" else "Marked by hand"
    val seeRubric = if (ar) "انظر سلّم التقدير" else "See the rubric"
    val rubric = if (ar) "سلّم التقدير" else "Marking rubric"
    val criterion = if (ar) "المعيار" else "Criterion"
    val description = if (ar) "الوصف" else "Description"
    val noRubric = if (ar) "لا يوجد سلّم تقدير لهذا السؤال" else "No rubric for this question"
    val noEssays = if (ar) "لا توجد أسئلة مقالية في هذا الامتحان" else "This exam has no essay questions"
    val sheetHint = if (ar) "ظلّل دائرة واحدة لكل سؤال بقلم رصاص أو أزرق. لا تكتب خارج المربعات." else "Fill one circle per question in pencil or blue ink. Do not write outside the boxes."
    val seatingPlan = if (ar) "خريطة الجلوس" else "Seating plan"
    val hallList = if (ar) "كشف اللجنة" else "Hall list"
    val signature = if (ar) "التوقيع" else "Signature"
    val invigilator = if (ar) "الملاحظ" else "Invigilator"
    val draft = if (ar) "مسودة" else "DRAFT"
    val listSep = if (ar) "، " else ", "

    fun letter(i: Int): String = if (ar) AR_LETTERS.getOrElse(i) { (i + 1).toString() } else ('A' + i).toString()

    companion object {
        val AR_LETTERS = listOf("أ", "ب", "ج", "د", "هـ", "و", "ز", "ح", "ط", "ي")
    }
}
