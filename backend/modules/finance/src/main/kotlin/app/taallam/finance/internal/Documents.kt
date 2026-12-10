package app.taallam.finance.internal

import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.apache.pdfbox.Loader
import org.apache.pdfbox.pdmodel.PDDocument
import org.apache.pdfbox.pdmodel.PDPage
import org.apache.pdfbox.pdmodel.PDPageContentStream
import org.apache.pdfbox.pdmodel.common.PDRectangle
import org.apache.pdfbox.pdmodel.graphics.image.LosslessFactory
import org.apache.pdfbox.rendering.ImageType
import org.apache.pdfbox.rendering.PDFRenderer
import org.apache.poi.ss.usermodel.CellType
import org.apache.poi.ss.usermodel.HorizontalAlignment
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.slf4j.LoggerFactory
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import java.awt.Color
import java.awt.Font
import java.awt.Graphics2D
import java.awt.RenderingHints
import java.awt.image.BufferedImage
import java.io.ByteArrayOutputStream
import java.time.format.DateTimeFormatter
import java.util.UUID
import javax.imageio.ImageIO

/** Everything printed on a receipt, resolved once so A4 and thermal layouts show the same facts. */
data class ReceiptContent(
    val tenantName: String,
    val branchName: String,
    val number: String,
    val offline: Boolean,
    val issuedAt: String,
    val studentName: String,
    val studentCode: String,
    val amount: String,
    val method: String,
    val reference: String?,
    val lines: List<Pair<String, String>>,
    val cashier: String?,
    val status: String,
    val footer: String?,
)

/**
 * Draws right-to-left text with Java2D, which shapes Arabic and applies the bidi algorithm; PDFs embed the rendered
 * image (the same approach as student ID cards), so no font has to be embedded. Servers need a font with Arabic glyphs.
 */
internal object Raster {
    fun canvas(w: Int, h: Int): Pair<BufferedImage, Graphics2D> {
        val img = BufferedImage(w, h, BufferedImage.TYPE_INT_RGB)
        val g = img.createGraphics()
        g.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON)
        g.setRenderingHint(RenderingHints.KEY_TEXT_ANTIALIASING, RenderingHints.VALUE_TEXT_ANTIALIAS_ON)
        g.color = Color.WHITE
        g.fillRect(0, 0, w, h)
        g.color = Color.BLACK
        return img to g
    }

    fun right(g: Graphics2D, text: String, right: Int, baseline: Int) = g.drawString(text, (right - g.fontMetrics.stringWidth(text)).coerceAtLeast(2), baseline)
    fun left(g: Graphics2D, text: String, left: Int, baseline: Int) = g.drawString(text, left, baseline)
    fun center(g: Graphics2D, text: String, width: Int, baseline: Int) = g.drawString(text, ((width - g.fontMetrics.stringWidth(text)) / 2).coerceAtLeast(2), baseline)

    /** Cuts [text] so it fits [max] pixels, ending with an ellipsis. */
    fun fit(g: Graphics2D, text: String, max: Int): String {
        if (g.fontMetrics.stringWidth(text) <= max) return text
        var t = text
        while (t.isNotEmpty() && g.fontMetrics.stringWidth("$t…") > max) t = t.dropLast(1)
        return "$t…"
    }

    fun png(img: BufferedImage): ByteArray = ByteArrayOutputStream().also { ImageIO.write(img, "png", it) }.toByteArray()

    fun pdf(pages: List<BufferedImage>, size: PDRectangle): ByteArray = PDDocument().use { doc ->
        pages.forEach { img ->
            val page = PDPage(size)
            doc.addPage(page)
            val pd = LosslessFactory.createFromImage(doc, img)
            PDPageContentStream(doc, page).use { it.drawImage(pd, 0f, 0f, size.width, size.height) }
        }
        ByteArrayOutputStream().also { doc.save(it) }.toByteArray()
    }
}

@Component
class ReceiptDocuments(
    private val receipts: ReceiptRepository,
    private val payments: PaymentRepository,
    private val allocations: PaymentAllocationRepository,
    private val invoices: InvoiceRepository,
    private val settings: FinanceSettingRepository,
    private val people: PeopleApi,
    private val identity: IdentityApi,
    private val tenancy: TenancyApi,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val documents: DocumentsApi,
    private val templates: DocumentTemplatesApi,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Transactional(readOnly = true)
    fun content(receiptId: UUID): ReceiptContent {
        val r = receipts.findById(receiptId).filter { !it.isDeleted }.orElseThrow { NotFoundException("Receipt", receiptId) }
        val p = payments.findById(r.paymentId).get()
        if (!access.visible(p.studentId, p.branchId)) throw NotFoundException("Receipt", receiptId)
        val tenant = tenancy.tenantInfo(TaallamContext.require().requireTenant())
        val branch = tenancy.branches().firstOrNull { it.id == p.branchId }
        val student = people.studentSummaries(listOf(p.studentId)).firstOrNull()
        val allocs = allocations.findAllByPaymentIdAndDeletedAtIsNull(p.id)
        val numbers = invoices.findAllById(allocs.map { it.invoiceId }).associate { it.id to it.number }
        val at = (p.postedAt ?: p.collectedAt).atZone(calendar.zone())
        val unallocated = p.amountMinor - allocs.sumOf { it.amountMinor }
        return ReceiptContent(
            tenant?.name?.ar ?: "", branch?.name?.ar ?: "", r.number, r.offline, at.format(DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm")),
            student?.fullName?.ar ?: access.external(p.studentId)?.displayName ?: "", student?.studentCode ?: "", "${Signatures.major(p.amountMinor)} ${p.currency}", methodLabel(p.method), p.reference,
            allocs.map { (numbers[it.invoiceId] ?: "-") to Signatures.major(it.amountMinor) } + (if (unallocated > 0) listOf("رصيد دائن" to Signatures.major(unallocated)) else emptyList()),
            p.cashierId?.let { identity.displayName(it) }, p.status.name, settings.findFirstByDeletedAtIsNull()?.receiptFooter,
        )
    }

    /** The institution's own receipt layout when it has one, else the built-in A4 page. */
    fun a4(c: ReceiptContent): ByteArray = fromTemplate(DocumentKind.RECEIPT_A4, c) ?: drawA4(c)

    /** The same for the 80 mm roll, as a PNG 576 px wide. */
    fun thermal(c: ReceiptContent): ByteArray = fromTemplate(DocumentKind.RECEIPT_80MM, c)?.let(::roll) ?: drawThermal(c)

    /** Null without a template, and when the renderer is down: the cash desk still hands out a receipt. */
    private fun fromTemplate(kind: DocumentKind, c: ReceiptContent): ByteArray? {
        if (!documents.available || !templates.hasTemplate(kind, "ar")) return null
        val fields = mapOf(
            "branch" to c.branchName, "number" to c.number, "issuedAt" to c.issuedAt, "studentName" to c.studentName, "studentCode" to c.studentCode, "amount" to c.amount, "method" to c.method, "reference" to c.reference,
            "cashier" to c.cashier, "statusNote" to c.status.takeIf { it != PaymentStatus.POSTED.name }?.let(::statusLabel), "offline" to c.offline, "footer" to c.footer,
            "lines" to c.lines.map { (invoice, amount) -> mapOf("invoice" to invoice, "lineAmount" to amount) },
        )
        return runCatching { documents.renderPdf(templates.page(kind, c.number, "ar", BuiltInPage(""), listOf(fields))) }
            .onFailure { log.warn("Receipt template not printed, using the built-in receipt: {}", it.message) }.getOrNull()
    }

    /** PDF pages 72 mm wide → one strip at 203 dpi without the blank end. */
    private fun roll(pdf: ByteArray): ByteArray = Loader.loadPDF(pdf).use { doc ->
        val w = 576
        val pages = List(doc.numberOfPages) { i -> PDFRenderer(doc).renderImage(i, w / doc.getPage(i).mediaBox.width, ImageType.RGB) }.map { img ->
            val last = (img.height - 1 downTo 0).firstOrNull { y -> (0 until img.width).any { x -> img.getRGB(x, y) and 0xFFFFFF != 0xFFFFFF } } ?: -1
            img to last + 1
        }
        val (out, g) = Raster.canvas(w, pages.sumOf { it.second } + 24)
        var y = 0
        pages.forEach { (img, h) -> if (h > 0) g.drawImage(img.getSubimage(0, 0, img.width, h), 0, y, null); y += h }
        g.dispose()
        Raster.png(out)
    }

    /** A4 portrait at 150 dpi (1240 × 1754 px). */
    private fun drawA4(c: ReceiptContent): ByteArray {
        val w = 1240
        val (img, g) = Raster.canvas(w, 1754)
        try {
            val r = w - 90
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 44); Raster.right(g, c.tenantName, r, 130)
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 30); Raster.right(g, c.branchName, r, 180)
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 40); Raster.left(g, "إيصال استلام نقدية", 90, 130)
            g.font = Font(Font.MONOSPACED, Font.BOLD, 30); Raster.left(g, c.number, 90, 180)
            g.drawLine(90, 215, r, 215)
            var y = 290
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 32)
            listOfNotNull(
                "التاريخ" to c.issuedAt, "الطالب" to "${c.studentName} (${c.studentCode})", "المبلغ" to c.amount, "طريقة السداد" to c.method,
                c.reference?.let { "المرجع" to it }, c.cashier?.let { "الكاشير" to it },
            ).forEach { (label, value) ->
                Raster.right(g, "$label:", r, y)
                Raster.right(g, Raster.fit(g, value, 760), r - 260, y)
                y += 60
            }
            y += 30
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 30)
            Raster.right(g, "الفاتورة", r, y); Raster.left(g, "المبلغ", 90, y)
            g.drawLine(90, y + 15, r, y + 15)
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 30)
            c.lines.forEach { (inv, amount) -> y += 55; Raster.right(g, inv, r, y); Raster.left(g, amount, 90, y) }
            if (c.status != PaymentStatus.POSTED.name) {
                g.color = Color(0xB00020); g.font = Font(Font.SANS_SERIF, Font.BOLD, 46); y += 110; Raster.center(g, statusLabel(c.status), w, y); g.color = Color.BLACK
            }
            if (c.offline) { g.font = Font(Font.SANS_SERIF, Font.PLAIN, 24); y += 70; Raster.right(g, "صدر دون اتصال من دفتر إيصالات محجوز", r, y) }
            c.footer?.let { g.font = Font(Font.SANS_SERIF, Font.PLAIN, 24); Raster.center(g, it, w, 1660) }
        } finally {
            g.dispose()
        }
        return Raster.pdf(listOf(img), PDRectangle.A4)
    }

    /** 80 mm roll, 72 mm printable at 203 dpi = 576 px wide; monochrome-friendly PNG for ESC/POS raster printing. */
    private fun drawThermal(c: ReceiptContent): ByteArray {
        val w = 576
        val h = 520 + c.lines.size * 38 + (if (c.footer != null) 60 else 0) + (if (c.status != PaymentStatus.POSTED.name) 60 else 0)
        val (img, g) = Raster.canvas(w, h)
        try {
            val r = w - 12
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 30); Raster.center(g, Raster.fit(g, c.tenantName, w - 20), w, 40)
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 22); Raster.center(g, Raster.fit(g, c.branchName, w - 20), w, 74)
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 26); Raster.center(g, "إيصال استلام", w, 116)
            g.font = Font(Font.MONOSPACED, Font.BOLD, 24); Raster.center(g, c.number, w, 150)
            g.drawLine(12, 166, r, 166)
            var y = 204
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 22)
            listOfNotNull("التاريخ" to c.issuedAt, "الطالب" to c.studentName, "الكود" to c.studentCode, "الطريقة" to c.method, c.reference?.let { "المرجع" to it })
                .forEach { (l, v) -> Raster.right(g, l, r, y); Raster.left(g, Raster.fit(g, v, 400), 12, y); y += 36 }
            g.drawLine(12, y - 14, r, y - 14)
            y += 18
            c.lines.forEach { (inv, amount) -> Raster.right(g, inv, r, y); Raster.left(g, amount, 12, y); y += 38 }
            g.drawLine(12, y - 14, r, y - 14)
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 30); y += 26
            Raster.right(g, "الإجمالي", r, y); Raster.left(g, c.amount, 12, y)
            if (c.status != PaymentStatus.POSTED.name) { y += 56; Raster.center(g, statusLabel(c.status), w, y) }
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 20)
            c.cashier?.let { y += 48; Raster.center(g, "الكاشير: $it", w, y) }
            c.footer?.let { y += 46; Raster.center(g, Raster.fit(g, it, w - 20), w, y) }
        } finally {
            g.dispose()
        }
        return Raster.png(img)
    }

    private fun statusLabel(s: String) = when (s) { "REVERSED" -> "ملغي"; "PARTIALLY_REFUNDED" -> "مسترد جزئيًا"; else -> s }

    private fun methodLabel(m: PaymentMethod) = when (m) {
        PaymentMethod.CASH -> "نقدي"; PaymentMethod.TRANSFER -> "تحويل بنكي"; PaymentMethod.CARD -> "بطاقة"; PaymentMethod.WALLET -> "محفظة إلكترونية"
        PaymentMethod.ONLINE -> "دفع إلكتروني"; PaymentMethod.CHEQUE -> "شيك"; PaymentMethod.KIOSK -> "فوري"
    }
}

/** TabularReport → XLSX (POI, right-to-left sheet, money as decimal numbers) or PDF (A4 landscape raster pages). */
@Component
class ReportExporter {
    fun xlsx(title: String, report: TabularReport, english: Boolean): ByteArray = XSSFWorkbook().use { wb ->
        val sheet = wb.createSheet(title.take(31))
        sheet.isRightToLeft = !english
        val bold = wb.createFont().apply { this.bold = true }
        val head = wb.createCellStyle().apply { setFont(bold); alignment = HorizontalAlignment.CENTER }
        val money = wb.createCellStyle().apply { dataFormat = wb.createDataFormat().getFormat("#,##0.00") }
        sheet.createRow(0).let { row -> report.columns.forEachIndexed { i, c -> row.createCell(i).apply { setCellValue(if (english) c.label.en ?: c.label.ar else c.label.ar); cellStyle = head } } }
        (report.rows + report.totals).forEachIndexed { r, data ->
            val row = sheet.createRow(r + 1)
            report.columns.forEachIndexed { i, c ->
                val v = data[c.key]
                val cell = row.createCell(i)
                when {
                    v == null -> cell.setBlank()
                    c.type == ColumnType.MONEY && v is Number -> { cell.setCellValue(v.toLong() / 100.0); cell.cellStyle = money }
                    v is Number -> cell.setCellValue(v.toDouble())
                    else -> cell.setCellValue(v.toString())
                }
                if (r == report.rows.size && cell.cellType != CellType.BLANK) cell.cellStyle = if (c.type == ColumnType.MONEY) money else head
            }
        }
        report.columns.indices.forEach { sheet.setColumnWidth(it, 18 * 256) }
        ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
    }

    /** A4 landscape at 120 dpi (1403 × 992 px), columns laid out right to left, 26 rows per page. */
    fun pdf(title: String, report: TabularReport): ByteArray {
        val w = 1403
        val h = 992
        val perPage = 26
        val all = report.rows + report.totals
        val pages = all.chunked(perPage).ifEmpty { listOf(emptyList()) }.mapIndexed { pageNo, chunk ->
            val (img, g) = Raster.canvas(w, h)
            try {
                val margin = 50
                val colW = (w - 2 * margin) / report.columns.size.coerceAtLeast(1)
                g.font = Font(Font.SANS_SERIF, Font.BOLD, 30); Raster.right(g, title, w - margin, 60)
                g.font = Font(Font.SANS_SERIF, Font.PLAIN, 16); Raster.left(g, "${pageNo + 1}", margin, 60)
                var y = 110
                g.font = Font(Font.SANS_SERIF, Font.BOLD, 17)
                report.columns.forEachIndexed { i, c -> Raster.right(g, Raster.fit(g, c.label.ar, colW - 8), w - margin - i * colW, y) }
                g.drawLine(margin, y + 10, w - margin, y + 10)
                g.font = Font(Font.SANS_SERIF, Font.PLAIN, 16)
                chunk.forEach { row ->
                    y += 31
                    if (row === report.totals) g.font = Font(Font.SANS_SERIF, Font.BOLD, 16)
                    report.columns.forEachIndexed { i, c ->
                        val v = row[c.key]
                        val text = when { v == null -> ""; c.type == ColumnType.MONEY && v is Number -> Signatures.major(v.toLong()); else -> v.toString() }
                        Raster.right(g, Raster.fit(g, text, colW - 8), w - margin - i * colW, y)
                    }
                }
            } finally {
                g.dispose()
            }
            img
        }
        return Raster.pdf(pages, PDRectangle(PDRectangle.A4.height, PDRectangle.A4.width))
    }
}
