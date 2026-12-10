package app.taallam.documents

/** Contract schema DocumentKind: the papers an institution may lay out itself. */
enum class DocumentKind {
    EXAM, ANSWER_KEY, RUBRIC, BUBBLE_SHEET, SEATING_PLAN, HALL_LIST, REPORT_CARD, TRANSCRIPT, RECEIPT_A4, RECEIPT_80MM, INVOICE, ID_CARD, CERTIFICATE, STATEMENT, PAYSLIP
}

/** Markup built by the system itself (escaped with [Html]), placed in a template as it is. */
@JvmInline
value class TrustedHtml(val html: String)

/** The page a module prints when the institution has no template of its own; its [css] also styles `{{{content}}}` inside a template. */
data class BuiltInPage(val body: String, val css: String = "", val pageNumbers: Boolean = true, val landscape: Boolean = false)

/**
 * Document templates (M35): an institution's own layout for a printed paper. A module describes the document as data and
 * as its built-in page; the institution's default template for the kind and language is used when there is one.
 */
interface DocumentTemplatesApi {
    fun hasTemplate(kind: DocumentKind, lang: String): Boolean

    /**
     * The page to print with [DocumentsApi.renderPdf]. [copies] holds the template fields of each copy (one per exam
     * variant, hall or student), each starting on a new page; values are text, numbers, booleans, [TrustedHtml], or lists
     * of maps for repeated rows. `school`, `primaryColor` and `date` are added.
     */
    fun page(kind: DocumentKind, title: String, lang: String, builtIn: BuiltInPage, copies: List<Map<String, Any?>>): String
}
