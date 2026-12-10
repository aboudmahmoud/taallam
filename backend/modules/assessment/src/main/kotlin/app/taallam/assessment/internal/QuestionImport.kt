package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.curriculum.SyllabusCodes
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportCommitted
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRow
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.imports.ImportSession
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.apache.poi.xwpf.usermodel.XWPFDocument
import org.apache.poi.xwpf.usermodel.XWPFStyle
import org.openxmlformats.schemas.wordprocessingml.x2006.main.CTStyle
import org.openxmlformats.schemas.wordprocessingml.x2006.main.STStyleType
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import java.io.ByteArrayOutputStream
import java.io.InputStream
import java.math.BigDecimal
import java.util.UUID

/**
 * Text written in an import (a cell or a Word paragraph) as a RichDoc: one paragraph per line, and `$…$` as an inline
 * equation, so `$\frac{1}{2}$` in a spreadsheet prints as a typeset fraction.
 */
object ImportText {
    fun doc(text: String): Map<String, Any?> = mapOf("type" to "doc", "content" to text.split('\n').map { it.trim() }.filter { it.isNotEmpty() }.map { paragraph(it) })

    fun paragraph(line: String): Map<String, Any?> {
        val parts = ArrayList<Map<String, Any?>>()
        val m = Regex("""\$([^$]{1,4000})\$""")
        var at = 0
        m.findAll(line).forEach { hit ->
            if (hit.range.first > at) parts += mapOf("type" to "text", "text" to line.substring(at, hit.range.first))
            parts += mapOf("type" to "mathInline", "attrs" to mapOf("latex" to hit.groupValues[1].trim()))
            at = hit.range.last + 1
        }
        if (at < line.length) parts += mapOf("type" to "text", "text" to line.substring(at))
        return mapOf("type" to "paragraph", "content" to parts)
    }

    private val TYPES = mapOf(
        "اختيار من متعدد" to QuestionType.SINGLE_CHOICE, "اختيار" to QuestionType.SINGLE_CHOICE, "اختيارات متعددة" to QuestionType.MULTIPLE_CHOICE,
        "صواب وخطأ" to QuestionType.TRUE_FALSE, "صح وخطأ" to QuestionType.TRUE_FALSE, "أكمل" to QuestionType.FILL_BLANK, "توصيل" to QuestionType.MATCHING,
        "ترتيب" to QuestionType.ORDERING, "عددي" to QuestionType.NUMERIC, "إجابة قصيرة" to QuestionType.SHORT_ANSWER, "مقالي" to QuestionType.ESSAY,
    )

    fun type(raw: String?): QuestionType? {
        val s = raw?.trim()?.takeIf { it.isNotEmpty() } ?: return null
        return runCatching { QuestionType.valueOf(s.uppercase().replace(' ', '_').replace('-', '_')) }.getOrNull() ?: TYPES[s]
    }

    fun bool(raw: String?): Boolean? = when (raw?.trim()?.lowercase()) {
        "true", "t", "yes", "صح", "صواب", "ص", "نعم", "1" -> true
        "false", "f", "no", "خطأ", "خطا", "خ", "لا", "0" -> false
        else -> null
    }

    fun decimal(raw: String?): BigDecimal? = raw?.let { ImportChecks.latinDigits(it).trim().replace('٫', '.').replace(',', '.').toBigDecimalOrNull() }

    /** "12.5 ± 0.1 سم" or "12.5 +- 0.1" → value, tolerance, unit. */
    fun numeric(raw: String): Map<String, Any?>? {
        val s = ImportChecks.latinDigits(raw).trim().replace('٫', '.')
        val m = Regex("""^(-?\d+(?:\.\d+)?)\s*(?:(?:±|\+-|\+/-)\s*(\d+(?:\.\d+)?))?\s*(.*)$""").matchEntire(s) ?: return null
        return mapOf("value" to m.groupValues[1].toBigDecimal(), "tolerance" to (m.groupValues[2].toBigDecimalOrNull() ?: BigDecimal.ZERO), "unit" to m.groupValues[3].trim().ifEmpty { null })
    }
}

/**
 * Excel/CSV import of questions (R11.4) through the import engine (entity `QUESTIONS`): one row per question, up to six
 * options in columns A–F with the correct letter(s) in `correct`; answers of other types in `answer`.
 */
@Component
class QuestionImportHandler(
    private val questions: QuestionService,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val tenancy: TenancyApi,
) : ImportHandler {
    override val entity = "QUESTIONS"
    override val columns = listOf(
        ImportColumn("subjectCode", LocalizedText("كود المادة", "Subject code"), true, "MATH"),
        ImportColumn("type", LocalizedText("نوع السؤال", "Question type"), true, "SINGLE_CHOICE"),
        ImportColumn("stem", LocalizedText("نص السؤال", "Question"), true, "ناتج $\\frac{1}{2}+\\frac{1}{4}$ يساوي"),
        ImportColumn("optionA", LocalizedText("الاختيار أ", "Option A"), false, "$\\frac{3}{4}$"),
        ImportColumn("optionB", LocalizedText("الاختيار ب", "Option B"), false, "$\\frac{2}{6}$"),
        ImportColumn("optionC", LocalizedText("الاختيار ج", "Option C"), false, "1"),
        ImportColumn("optionD", LocalizedText("الاختيار د", "Option D"), false, ""),
        ImportColumn("optionE", LocalizedText("الاختيار هـ", "Option E"), false, ""),
        ImportColumn("optionF", LocalizedText("الاختيار و", "Option F"), false, ""),
        ImportColumn("correct", LocalizedText("الإجابة الصحيحة (حرف)", "Correct option letter(s)"), false, "A"),
        ImportColumn("answer", LocalizedText("الإجابة (لغير الاختيار)", "Answer (other types)"), false, ""),
        ImportColumn("marks", LocalizedText("الدرجة", "Marks"), false, "1"),
        ImportColumn("difficulty", LocalizedText("الصعوبة (1-5)", "Difficulty (1-5)"), false, "2"),
        ImportColumn("bloomLevel", LocalizedText("مستوى بلوم", "Bloom level"), false, "APPLY"),
        ImportColumn("gradeCode", LocalizedText("كود الصف", "Grade code"), false, ""),
        ImportColumn("unitCode", LocalizedText("كود الوحدة", "Unit code"), false, "U1"),
        ImportColumn("lessonCode", LocalizedText("كود الدرس", "Lesson code"), false, "L2"),
        ImportColumn("lang", LocalizedText("اللغة", "Language"), false, "ar"),
        ImportColumn("tags", LocalizedText("وسوم (مفصولة بفاصلة)", "Tags (comma separated)"), false, "كسور"),
    )

    override fun open(options: Map<String, Any?>): ImportSession = object : ImportSession {
        private val codes = HashMap<Pair<UUID, UUID?>, SyllabusCodes>()

        override fun validate(row: ImportRow): List<ImportError> = when (val r = build(row)) {
            is Either.Left -> r.errors
            is Either.Right -> runCatching { QuestionRules.validate(r.value) }.exceptionOrNull()?.let { e ->
                listOf(ImportError(((e as? DomainException)?.properties?.get("field") as? String) ?: "stem", (e as? DomainException)?.code ?: "invalid", e.message ?: "Invalid"))
            } ?: emptyList()
        }

        override fun commit(row: ImportRow): ImportCommitted {
            val w = (build(row) as? Either.Right)?.value ?: throw DomainException("invalid-question", "Row is not valid")
            return ImportCommitted(ImportRowOutcome.CREATED, questions.create(w, QuestionSource.IMPORT).id)
        }

        private fun build(row: ImportRow): Either {
            val errors = ArrayList<ImportError>()
            errors += ImportChecks.required(row, listOf("subjectCode", "type", "stem"))
            if (errors.isNotEmpty()) return Either.Left(errors)
            val subject = academic.subjectByCode(row["subjectCode"]!!) ?: return Either.Left(listOf(ImportError("subjectCode", "unknown", "Unknown subject code")))
            val type = ImportText.type(row["type"]) ?: return Either.Left(listOf(ImportError("type", "invalid", "Unknown question type")))
            val gradeId = row["gradeCode"]?.let { code -> gradeByCode(code) ?: return Either.Left(listOf(ImportError("gradeCode", "unknown", "Unknown grade code"))) }
            val syllabus = if (row["unitCode"] != null || row["lessonCode"] != null) codes.getOrPut(subject.id to gradeId) { curriculum.syllabusNodesByCode(subject.id, gradeId) } else null
            val unit = row["unitCode"]?.let { syllabus!!.units[it] ?: return Either.Left(listOf(ImportError("unitCode", "unknown", "No unit with this code in the subject's syllabus"))) }
            val lesson = row["lessonCode"]?.let { syllabus!!.lessons[it] ?: return Either.Left(listOf(ImportError("lessonCode", "unknown", "No lesson with this code in the subject's syllabus"))) }
            val letters = listOf("A", "B", "C", "D", "E", "F")
            val optionTexts = letters.mapNotNull { l -> row["option$l"]?.let { l to it } }
            val correct = row["correct"].orEmpty().uppercase().map { arabicLetter(it) }.filter { it in letters }.toSet()
            val options = optionTexts.map { (l, text) -> OptionDto(ImportText.doc(text), l in correct) }
            val answer = row["answer"]
            val spec: Map<String, Any?>? = when (type) {
                QuestionType.TRUE_FALSE -> ImportText.bool(answer)?.let { mapOf("value" to it) } ?: return Either.Left(listOf(ImportError("answer", "invalid", "Write true or false (صح / خطأ)")))
                QuestionType.NUMERIC -> answer?.let { ImportText.numeric(it) } ?: return Either.Left(listOf(ImportError("answer", "invalid", "Write the number, optionally ± tolerance")))
                QuestionType.FILL_BLANK -> answer?.let { a -> mapOf("blanks" to a.split('|').map { b -> b.split('/').map { it.trim() }.filter { it.isNotEmpty() } }) }
                    ?: return Either.Left(listOf(ImportError("answer", "required", "List the blanks separated by |")))
                QuestionType.SHORT_ANSWER -> mapOf("accepted" to answer?.split('/')?.map { it.trim() }?.filter { it.isNotEmpty() }.orEmpty())
                QuestionType.MATCHING -> answer?.let { a -> mapOf("pairs" to a.split('|').map { p -> p.split('=', limit = 2).let { mapOf("left" to it[0].trim(), "right" to it.getOrNull(1)?.trim()) } }) }
                    ?: return Either.Left(listOf(ImportError("answer", "required", "Write pairs as left = right separated by |")))
                QuestionType.ORDERING -> answer?.let { a -> mapOf("items" to a.split('|').map { it.trim() }) }
                    ?: return Either.Left(listOf(ImportError("answer", "required", "Write the items in the right order separated by |")))
                else -> null
            }
            val marks = row["marks"]?.let { ImportText.decimal(it) ?: return Either.Left(listOf(ImportError("marks", "invalid", "Marks must be a number"))) } ?: BigDecimal.ONE
            val difficulty = row["difficulty"]?.let { ImportChecks.parseInt(it) ?: return Either.Left(listOf(ImportError("difficulty", "invalid", "Difficulty is 1 to 5"))) } ?: 3
            val bloom = row["bloomLevel"]?.let { b -> runCatching { BloomLevel.valueOf(b.trim().uppercase()) }.getOrNull() ?: return Either.Left(listOf(ImportError("bloomLevel", "invalid", "Unknown Bloom level"))) }
            return Either.Right(
                QuestionWriteDto(
                    subject.id, gradeId ?: lesson?.gradeNodeId ?: unit?.gradeNodeId, lesson?.unitId ?: unit?.id, lesson?.id, null, type, difficulty, bloom, marks,
                    row["lang"]?.trim()?.lowercase() ?: "ar", row["tags"]?.split(',', '،')?.map { it.trim() }?.filter { it.isNotEmpty() }.orEmpty(),
                    ImportText.doc(row["stem"]!!), options, spec,
                ),
            )
        }

        private fun gradeByCode(code: String): UUID? = tenancy.branchIds().firstNotNullOfOrNull { b -> academic.gradeByCode(b, code)?.id }
    }

    private fun arabicLetter(c: Char): String = when (c) {
        'أ', 'ا' -> "A"; 'ب' -> "B"; 'ج' -> "C"; 'د' -> "D"; 'ه' -> "E"; 'و' -> "F"
        else -> c.toString()
    }

    sealed interface Either {
        data class Left(val errors: List<ImportError>) : Either
        data class Right(val value: QuestionWriteDto) : Either
    }
}

data class WordImportRequest(val fileId: UUID, val subjectId: UUID, val gradeNodeId: UUID? = null, val commit: Boolean = false)

data class WordImportProblem(val question: Int, val code: String, val message: String, val field: String? = null)

data class WordImportReport(val questions: Int, val valid: Int, val problems: List<WordImportProblem>, val createdIds: List<UUID>, val committed: Boolean)

/**
 * Word import (R11.4): a document made from the template, where paragraph styles mark the parts of each question —
 * TaallamQuestion (starts a question; following plain paragraphs continue the text), TaallamMeta ("type: …; marks: …"),
 * TaallamOption / TaallamCorrect (choices), TaallamAnswer (answers of other types, one per paragraph). `$…$` is an
 * equation. Validation reports every problem before anything is saved; committing saves all or nothing.
 */
@Service
class WordQuestionImport(
    private val questions: QuestionService,
    private val files: FilesApi,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) {
    data class Draft(val number: Int, val stem: StringBuilder = StringBuilder(), val meta: MutableMap<String, String> = LinkedHashMap(),
                     val options: MutableList<Pair<String, Boolean>> = ArrayList(), val answers: MutableList<String> = ArrayList())

    fun run(r: WordImportRequest): WordImportReport {
        val file = files.requireOwnReadyFile(r.fileId, FilePurpose.IMPORT)
        if (!file.fileName.lowercase().endsWith(".docx")) throw DomainException("invalid-file", "Upload a .docx made from the template")
        val drafts = files.open(r.fileId).use { parse(it) }
        if (drafts.isEmpty()) throw DomainException("no-questions", "No paragraph uses the TaallamQuestion style")
        if (drafts.size > 500) throw DomainException("too-many-questions", "At most 500 questions per file")
        academic.subject(r.subjectId) ?: throw DomainException("invalid-question", "Unknown subject")
        val codes = curriculum.syllabusNodesByCode(r.subjectId, r.gradeNodeId)
        val problems = ArrayList<WordImportProblem>()
        val writes = drafts.mapNotNull { d ->
            try {
                toWrite(d, r, codes).also { QuestionRules.validate(it) }
            } catch (e: DomainException) {
                problems += WordImportProblem(d.number, e.code, e.message ?: e.code, e.properties["field"] as? String)
                null
            }
        }
        if (!r.commit || problems.isNotEmpty()) return WordImportReport(drafts.size, writes.size, problems, emptyList(), false)
        val ids = tx.newTransaction { writes.map { questions.create(it, QuestionSource.IMPORT).id } }
        audit.record("question.import-word", "Question", null, after = mapOf("count" to ids.size, "fileId" to r.fileId))
        return WordImportReport(drafts.size, writes.size, emptyList(), ids, true)
    }

    internal fun parse(input: InputStream): List<Draft> = XWPFDocument(input).use { doc ->
        val out = ArrayList<Draft>()
        var current: Draft? = null
        for (p in doc.paragraphs) {
            val styleId = p.getStyleID()
            val style = styleId?.let { doc.getStyles()?.getStyle(it)?.getName() ?: it }?.replace(" ", "")?.lowercase() ?: ""
            val text = p.getText().trim()
            when {
                style.endsWith("taallamquestion") -> { current = Draft(out.size + 1).also { it.stem.append(text); out += it } }
                current == null -> Unit
                style.endsWith("taallammeta") -> text.split(';', '|', '؛').forEach { part ->
                    val kv = part.split(':', limit = 2)
                    if (kv.size == 2) current.meta[kv[0].trim().lowercase()] = kv[1].trim()
                }
                style.endsWith("taallamcorrect") -> current.options += text to true
                style.endsWith("taallamoption") -> current.options += text to false
                style.endsWith("taallamanswer") -> if (text.isNotEmpty()) current.answers += text
                text.isNotEmpty() && current.options.isEmpty() && current.answers.isEmpty() -> current.stem.append('\n').append(text)
            }
        }
        out
    }

    private fun toWrite(d: Draft, r: WordImportRequest, codes: SyllabusCodes): QuestionWriteDto {
        fun meta(vararg keys: String) = keys.firstNotNullOfOrNull { d.meta[it] }
        fun bad(field: String, message: String): Nothing = throw DomainException("invalid-question", message, mapOf("field" to field))
        val type = meta("type", "النوع")?.let { ImportText.type(it) ?: bad("type", "Unknown question type") }
            ?: if (d.options.isNotEmpty()) (if (d.options.count { it.second } > 1) QuestionType.MULTIPLE_CHOICE else QuestionType.SINGLE_CHOICE) else QuestionType.ESSAY
        val marks = meta("marks", "الدرجة")?.let { ImportText.decimal(it) ?: bad("marks", "Marks must be a number") } ?: BigDecimal.ONE
        val difficulty = meta("difficulty", "الصعوبة")?.let { ImportChecks.parseInt(it) ?: bad("difficulty", "Difficulty is 1 to 5") } ?: 3
        val bloom = meta("bloom", "بلوم", "المستوى")?.let { b -> runCatching { BloomLevel.valueOf(b.uppercase()) }.getOrNull() ?: bad("bloom", "Unknown Bloom level") }
        val unit = meta("unit", "الوحدة")?.let { codes.units[it] ?: bad("unit", "No unit with this code") }
        val lesson = meta("lesson", "الدرس")?.let { codes.lessons[it] ?: bad("lesson", "No lesson with this code") }
        val a = d.answers
        val spec: Map<String, Any?>? = when (type) {
            QuestionType.TRUE_FALSE -> mapOf("value" to (a.firstOrNull()?.let { ImportText.bool(it) } ?: bad("answer", "Write صح or خطأ in a TaallamAnswer paragraph")))
            QuestionType.NUMERIC -> a.firstOrNull()?.let { ImportText.numeric(it) } ?: bad("answer", "Write the number in a TaallamAnswer paragraph")
            QuestionType.FILL_BLANK -> mapOf("blanks" to a.map { b -> b.split('/').map { it.trim() }.filter { it.isNotEmpty() } })
            QuestionType.SHORT_ANSWER -> mapOf("accepted" to a.flatMap { it.split('/') }.map { it.trim() }.filter { it.isNotEmpty() })
            QuestionType.MATCHING -> mapOf("pairs" to a.map { p -> p.split('=', limit = 2).let { mapOf("left" to it[0].trim(), "right" to it.getOrNull(1)?.trim()) } })
            QuestionType.ORDERING -> mapOf("items" to a)
            else -> null
        }
        val rubric = if (type == QuestionType.ESSAY && a.isNotEmpty()) mapOf("criteria" to a.map { c ->
            val parts = c.split('=', limit = 2)
            mapOf("title" to parts[0].trim(), "marks" to (parts.getOrNull(1)?.let { ImportText.decimal(it) } ?: bad("answer", "Write rubric lines as criterion = marks")))
        }) else null
        return QuestionWriteDto(
            r.subjectId, r.gradeNodeId ?: lesson?.gradeNodeId ?: unit?.gradeNodeId, lesson?.unitId ?: unit?.id, lesson?.id, null, type, difficulty, bloom, marks,
            meta("lang", "اللغة") ?: "ar", meta("tags", "الوسوم")?.split(',', '،')?.map { it.trim() }?.filter { it.isNotEmpty() }.orEmpty(),
            ImportText.doc(d.stem.toString()), d.options.map { (text, correct) -> OptionDto(ImportText.doc(text), correct) }, spec, rubric,
        )
    }

    /** The Word template: the six styles, how to use them, and one example of each common type. */
    fun template(): ByteArray = XWPFDocument().use { doc ->
        val styles = doc.createStyles()
        listOf("TaallamQuestion" to "1F4E79", "TaallamMeta" to "7F7F7F", "TaallamOption" to "000000", "TaallamCorrect" to "00703C", "TaallamAnswer" to "7030A0").forEach { (id, color) ->
            val ct = CTStyle.Factory.newInstance()
            ct.setStyleId(id)
            ct.addNewName().setVal(id)
            ct.setType(STStyleType.PARAGRAPH)
            ct.addNewBasedOn().setVal("Normal")
            ct.addNewQFormat()
            ct.addNewPPr().addNewBidi()
            ct.addNewRPr().let { rpr -> rpr.addNewRtl(); rpr.addNewColor().setVal(color); if (id == "TaallamQuestion") rpr.addNewB() }
            styles.addStyle(XWPFStyle(ct, styles))
        }
        fun para(text: String, style: String? = null) {
            val p = doc.createParagraph()
            style?.let { p.setStyle(it) }
            (p.getCTPPr() ?: p.getCTP().addNewPPr()).addNewBidi()
            val run = p.createRun()
            (run.getCTR().getRPr() ?: run.getCTR().addNewRPr()).addNewRtl()
            run.setText(text)
        }
        para("قالب استيراد أسئلة تعلّم — استخدم الأنماط (Styles) لتحديد أجزاء كل سؤال:")
        para("TaallamQuestion: بداية سؤال جديد · TaallamMeta: النوع والدرجة والصعوبة · TaallamOption: اختيار · TaallamCorrect: الاختيار الصحيح · TaallamAnswer: إجابة الأنواع الأخرى")
        para("اكتب المعادلات بين علامتي $ مثل \$\\frac{1}{2}\$. احذف هذه الأمثلة واكتب أسئلتك.")
        para("ناتج \$\\frac{1}{2} + \\frac{1}{4}\$ يساوي:", "TaallamQuestion")
        para("type: SINGLE_CHOICE; marks: 1; difficulty: 2", "TaallamMeta")
        para("\$\\frac{3}{4}\$", "TaallamCorrect")
        para("\$\\frac{2}{6}\$", "TaallamOption")
        para("\$\\frac{1}{8}\$", "TaallamOption")
        para("العدد 7 عدد أولي.", "TaallamQuestion")
        para("type: TRUE_FALSE; marks: 1", "TaallamMeta")
        para("صح", "TaallamAnswer")
        para("أوجد قيمة \$x\$ إذا كان \$2x + 3 = 11\$", "TaallamQuestion")
        para("type: NUMERIC; marks: 2; difficulty: 3", "TaallamMeta")
        para("4", "TaallamAnswer")
        para("اشرح خطوات جمع كسرين مختلفي المقام مع مثال.", "TaallamQuestion")
        para("type: ESSAY; marks: 4", "TaallamMeta")
        para("توحيد المقامات = 2", "TaallamAnswer")
        para("صحة المثال = 2", "TaallamAnswer")
        ByteArrayOutputStream().also { doc.write(it) }.toByteArray()
    }
}
