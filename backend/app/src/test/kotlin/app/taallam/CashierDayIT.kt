package app.taallam

import app.taallam.finance.internal.FinanceJobs
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.FinanceTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import java.time.LocalDate
import java.time.YearMonth

/**
 * AT-4.2: a cashier's day — fee assignment with an automatic sibling discount, a shift, cash and card collection
 * with gap-free receipts, a four-eyes refund, closing with counted denominations and the variance, and the reports.
 * Also the parent's ledger scope, overdue/late-fee processing, expenses and payroll approval.
 */
class CashierDayIT : FinanceTest() {
    @Autowired lateinit var financeJobs: FinanceJobs
    @Autowired lateinit var tx: TenantTransactions

    @Test
    fun `cashier day from assignment to reconciliation`() {
        val today = schoolToday()
        val f = feeSchool("fin-day", "+201000004201")
        val token = f.s.token
        // Two siblings (same guardian) in G1-A; the younger one gets 10% off tuition automatically.
        val elder = createStudent(f.s, "سارة", birth = "2017-01-10").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        val younger = createStudent(f.s, "سليم", birth = "2018-03-02").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        val loner = createStudent(f.s, "نور", birth = "2018-04-04").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        guardian(token, elder, "+201042010001", "والد سارة وسليم")
        guardian(token, younger, "+201042010001", "والد سارة وسليم")
        call(
            "POST", "/api/v1/discount-rules",
            mapOf(
                "kind" to "SIBLING", "name" to mapOf("ar" to "خصم الأخوة"), "valueType" to "PERCENT", "value" to 10,
                "conditions" to mapOf("siblingOrderFrom" to 2), "feeItemIds" to listOf(f.tuitionItem), "requiresApproval" to false,
            ),
            token,
        ).expect(201)

        val result = assign(f, classIds = listOf(f.s.classes.getValue("G1-A")))
        assertThat(result.get("assigned").asInt()).isEqualTo(3)
        assertThat(result.get("invoices").asInt()).isEqualTo(9)
        // Assigning again skips everyone (idempotent per student).
        assertThat(assign(f, studentIds = listOf(elder)).get("skipped").asInt()).isEqualTo(1)

        val elderInvoices = invoicesOf(token, elder)
        assertThat(elderInvoices.map { it.get("total").get("amountMinor").asLong() }).containsExactly(1_260_000L, 945_000L, 945_000L)
        assertThat(elderInvoices.map { it.get("number").asString() }).allMatch { it.matches(Regex("INV-\\d{4}-\\d{6}")) }
        val youngerInvoices = invoicesOf(token, younger)
        assertThat(youngerInvoices.sumOf { it.get("balance").get("amountMinor").asLong() }).isEqualTo(3_150_000L - 300_000L)
        assertThat(call("GET", "/api/v1/discount-grants", token = token).expect(200).values().single().get("status").asString()).isEqualTo("APPROVED")

        // Shift with a 500.00 float; one open shift per cashier and branch.
        val shift = call("POST", "/api/v1/cashier-shifts", mapOf("branchId" to f.s.branchId, "openingFloat" to money(50_000)), token).expect(201)
        val shiftId = shift.get("id").asString()
        assertThat(call("POST", "/api/v1/cashier-shifts", mapOf("branchId" to f.s.branchId, "openingFloat" to money(0)), token).status).isEqualTo(409)

        // Cash 10,000.00 → oldest installment first (partial); retried with the same key → the same payment.
        val cashKey = key()
        val cash = pay(token, mapOf("studentId" to elder, "method" to "CASH", "amount" to money(1_000_000)), cashKey).expect(201)
        assertThat(cash.get("status").asString()).isEqualTo("POSTED")
        assertThat(cash.get("allocations").values().single().get("invoiceId").asString()).isEqualTo(elderInvoices[0].get("id").asString())
        val receiptRegex = Regex("R-[A-Za-z0-9-]+-${today.year}-(\\d{6})")
        assertThat(receiptRegex.matchEntire(cash.get("receiptNumber").asString())!!.groupValues[1]).isEqualTo("000001")
        assertThat(pay(token, mapOf("studentId" to elder, "method" to "CASH", "amount" to money(1_000_000)), cashKey).expect(201).get("id").asString())
            .isEqualTo(cash.get("id").asString())

        // Card 5,000.00 with its POS reference, split explicitly over two invoices.
        val card = pay(
            token,
            mapOf(
                "studentId" to elder, "method" to "CARD", "amount" to money(500_000), "reference" to "POS-7781",
                "allocations" to listOf(
                    mapOf("invoiceId" to elderInvoices[0].get("id").asString(), "amount" to money(260_000)),
                    mapOf("invoiceId" to elderInvoices[1].get("id").asString(), "amount" to money(240_000)),
                ),
            ),
        ).expect(201)
        assertThat(receiptRegex.matchEntire(card.get("receiptNumber").asString())!!.groupValues[1]).isEqualTo("000002")
        assertThat(pay(token, mapOf("studentId" to elder, "method" to "CARD", "amount" to money(1_000))).body!!.get("code").asString()).isEqualTo("reference-required")
        assertThat(pay(token, mapOf("studentId" to elder, "method" to "CASH", "amount" to money(99_000_000))).body!!.get("code").asString()).isEqualTo("overpayment")
        assertThat(invoicesOf(token, elder)[0].get("status").asString()).isEqualTo("PAID")

        // Refund 2,000.00 of the cash payment: requested by the cashier, approved by the branch manager only.
        val manager = createStaff(f.s, "مدير الفرع", "+201042010009")
        val managerUser = call("GET", "/api/v1/staff/$manager", token = token).expect(200).get("userId").asString()
        grantRole(token, managerUser, "branch-manager", "BRANCH", f.s.branchId)
        val (managerToken, _) = loginOtp("fin-day", "+201042010009")
        val reversal = call(
            "POST", "/api/v1/payments/${cash.get("id").asString()}/reversals", mapOf("kind" to "REFUND", "amount" to money(200_000), "reason" to "رد جزء من المبلغ"),
            token, mapOf("Idempotency-Key" to key()),
        ).expect(201)
        val reviewPath = "/api/v1/payment-reversals/${reversal.get("id").asString()}/review"
        val queue = call("GET", "/api/v1/payment-reversals?status=REQUESTED", token = managerToken).expect(200)
        assertThat(queue.values().map { it.get("id").asString() }).containsExactly(reversal.get("id").asString())
        assertThat(call("POST", reviewPath, mapOf("decision" to "APPROVE"), token).body!!.get("code").asString()).isEqualTo("self-approval")
        assertThat(call("POST", reviewPath, mapOf("decision" to "APPROVE"), managerToken).expect(200).get("status").asString()).isEqualTo("POSTED")
        assertThat(call("GET", "/api/v1/payment-reversals?status=REQUESTED", token = managerToken).expect(200).values()).isEmpty()
        assertThat(call("GET", "/api/v1/payments?studentId=$elder", token = token).expect(200).get("items").values()
            .first { it.get("id").asString() == cash.get("id").asString() }.get("status").asString()).isEqualTo("PARTIALLY_REFUNDED")

        // Close: expected = 500 + 10,000 − 2,000 = 8,500.00; counted 8 × 1,000 + 4 × 100 = 8,400.00 → short 100.00.
        val closed = call(
            "POST", "/api/v1/cashier-shifts/$shiftId/close",
            mapOf("denominations" to listOf(mapOf("valueMinor" to 100_000, "count" to 8), mapOf("valueMinor" to 10_000, "count" to 4)), "note" to "عجز بسيط"), token,
        ).expect(200)
        assertThat(closed.get("expectedCash").get("amountMinor").asLong()).isEqualTo(850_000)
        assertThat(closed.get("countedCash").get("amountMinor").asLong()).isEqualTo(840_000)
        assertThat(closed.get("variance").get("amountMinor").asLong()).isEqualTo(-10_000)
        assertThat(closed.get("totalsByMethod").get("CARD").get("amountMinor").asLong()).isEqualTo(500_000)
        assertThat(pay(token, mapOf("studentId" to elder, "method" to "CASH", "amount" to money(1_000))).body!!.get("code").asString()).isEqualTo("shift-required")

        // Reports: JSON totals, XLSX and PDF files.
        val collections = call("GET", "/api/v1/finance/reports/daily-collections?from=$today&to=$today", token = token).expect(200)
        assertThat(collections.get("totals").get("gross").asLong()).isEqualTo(1_500_000)
        assertThat(collections.get("totals").get("refunded").asLong()).isEqualTo(200_000)
        assertThat(collections.get("totals").get("net").asLong()).isEqualTo(1_300_000)
        val recon = call("GET", "/api/v1/finance/reports/cashier-reconciliation?from=$today&to=$today", token = token).expect(200)
        assertThat(recon.get("rows").values().single().get("variance").asLong()).isEqualTo(-10_000)
        val aging = call("GET", "/api/v1/finance/reports/aging", token = token).expect(200)
        assertThat(aging.get("rows").values()).hasSize(3)
        val (xs, xlsx) = getBytes("/api/v1/finance/reports/outstanding?format=XLSX", token)
        assertThat(xs).isEqualTo(200)
        assertThat(xlsx.copyOfRange(0, 2).toString(Charsets.ISO_8859_1)).isEqualTo("PK")
        val (ps, pdf) = getBytes("/api/v1/finance/reports/revenue-by-fee-type?format=PDF", token)
        assertThat(ps).isEqualTo(200)
        assertThat(pdf.copyOfRange(0, 4).toString(Charsets.ISO_8859_1)).isEqualTo("%PDF")

        // Receipts: A4 PDF and 80 mm PNG.
        val receiptId = cash.get("receiptId").asString()
        assertThat(getBytes("/api/v1/receipts/$receiptId?layout=A4", token).second.copyOfRange(0, 4).toString(Charsets.ISO_8859_1)).isEqualTo("%PDF")
        val png = getBytes("/api/v1/receipts/$receiptId?layout=THERMAL_80MM", token).second
        val image = javax.imageio.ImageIO.read(png.inputStream())
        assertThat(image.width).isEqualTo(576)

        // Ledger: 31,500 billed − 15,000 paid + 2,000 refunded = 18,500.00, with a running balance per entry.
        val ledger = call("GET", "/api/v1/students/$elder/ledger", token = token).expect(200)
        assertThat(ledger.get("balance").get("amountMinor").asLong()).isEqualTo(1_850_000)
        val entries = ledger.get("entries").values().toList()
        assertThat(entries.last().get("runningBalance").get("amountMinor").asLong()).isEqualTo(1_850_000)
        assertThat(entries.map { it.get("kind").asString() }).contains("INVOICE", "PAYMENT", "REVERSAL")

        // The guardian sees their children only; payment receipts reached their inbox.
        val (parent, _) = loginOtp("fin-day", "+201042010001")
        assertThat(call("GET", "/api/v1/students/$younger/ledger", token = parent).status).isEqualTo(200)
        assertThat(call("GET", "/api/v1/students/$loner/ledger", token = parent).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/invoices?studentId=$loner", token = parent).status).isEqualTo(404)
        while (relay.relayOnce() > 0) { /* deliver finance.payment-posted */ }
        assertThat(call("GET", "/api/v1/notifications", token = parent).expect(200).get("items").values().map { it.get("eventKey").asString() })
            .contains("finance.receipt-issued")

        // Daily run: first installments are 10 days overdue → OVERDUE, guardians told once; 50.00 late fee after 3 days' grace.
        call("PUT", "/api/v1/finance/settings", mapOf("lateFee" to money(5_000), "lateFeeGraceDays" to 3, "reminderDaysBefore" to 3), token).expect(200)
        val tenantId = tenancy.findTenantIdByCode("fin-day")!!
        val first = tx.asSystem(tenantId) { financeJobs.runDaily(today) }
        assertThat(first.lateFees).isEqualTo(3) // every first installment: the refund reopened the elder one
        assertThat(first.reminders).isEqualTo(3)
        val again = tx.asSystem(tenantId) { financeJobs.runDaily(today) }
        assertThat(again.lateFees).isZero()
        assertThat(again.overdue).isZero()
        val youngerNow = invoicesOf(token, younger)
        assertThat(youngerNow.count { it.get("lines").get(0).get("description").get("ar").asString().startsWith("غرامة تأخير") }).isEqualTo(1)
        assertThat(youngerNow.first().get("status").asString()).isEqualTo("OVERDUE")
        val inbox = call("GET", "/api/v1/notifications", token = parent).expect(200).get("items").values().map { it.get("eventKey").asString() }
        assertThat(inbox.count { it == "finance.invoice-overdue" }).isEqualTo(2) // one per child, not repeated
        assertThat(inbox).contains("finance.installment-due")
    }

    @Test
    fun `expenses and payroll need a second person`() {
        val today = schoolToday()
        val f = feeSchool("fin-office", "+201000004202")
        val token = f.s.token
        val teacher = createStaff(f.s, "أ. هالة", "+201042020001", listOf("MATH"))
        call(
            "POST", "/api/v1/staff/$teacher/contracts",
            mapOf("kind" to "FULL_TIME", "startsOn" to today.minusMonths(3), "payBasis" to "MIXED", "monthlySalary" to money(900_000), "perSessionRate" to money(5_000)),
            token,
        ).expect(201)
        val manager = createStaff(f.s, "مدير", "+201042020009")
        grantRole(token, call("GET", "/api/v1/staff/$manager", token = token).expect(200).get("userId").asString(), "branch-manager", "BRANCH", f.s.branchId)
        val (managerToken, _) = loginOtp("fin-office", "+201042020009")

        val category = call("POST", "/api/v1/expense-categories", mapOf("name" to mapOf("ar" to "صيانة")), token).expect(201).get("id").asString()
        val expense = call(
            "POST", "/api/v1/expenses",
            mapOf("branchId" to f.s.branchId, "categoryId" to category, "amount" to money(120_000), "spentOn" to today, "description" to "إصلاح تكييف"), token,
        ).expect(201)
        assertThat(expense.get("status").asString()).isEqualTo("PENDING")
        val review = "/api/v1/expenses/${expense.get("id").asString()}/review"
        assertThat(call("POST", review, mapOf("decision" to "APPROVE"), token).body!!.get("code").asString()).isEqualTo("self-approval")
        assertThat(call("POST", review, mapOf("decision" to "APPROVE"), managerToken).expect(200).get("status").asString()).isEqualTo("APPROVED")
        assertThat(call("GET", "/api/v1/finance/reports/expenses?from=$today&to=$today", token = token).expect(200).get("totals").get("approved").asLong())
            .isEqualTo(120_000)

        val period = YearMonth.from(today).toString()
        val run = call("POST", "/api/v1/payroll-runs", mapOf("period" to period, "branchId" to f.s.branchId), token).expect(201)
        val line = run.get("lines").values().single()
        assertThat(line.get("staffId").asString()).isEqualTo(teacher)
        assertThat(line.get("base").get("amountMinor").asLong()).isEqualTo(900_000)
        assertThat(line.get("net").get("amountMinor").asLong()).isEqualTo(900_000)
        assertThat(call("POST", "/api/v1/payroll-runs", mapOf("period" to period, "branchId" to f.s.branchId), token).status).isEqualTo(409)
        val flow = "/api/v1/payroll-runs/${run.get("id").asString()}/workflow"
        assertThat(call("POST", flow, mapOf("action" to "POST"), managerToken).status).isEqualTo(409)
        assertThat(call("POST", flow, mapOf("action" to "APPROVE"), token).body!!.get("code").asString()).isEqualTo("self-approval")
        assertThat(call("POST", flow, mapOf("action" to "APPROVE"), managerToken).expect(200).get("status").asString()).isEqualTo("APPROVED")
        assertThat(call("POST", flow, mapOf("action" to "POST"), managerToken).expect(200).get("status").asString()).isEqualTo("POSTED")

        call("POST", "/api/v1/exchange-rates", mapOf("base" to "USD", "quote" to "EGP", "rate" to "48.25000000", "validFrom" to today), token).expect(201)
        assertThat(call("GET", "/api/v1/exchange-rates", token = token).expect(200).values().single().get("rate").asString()).isEqualTo("48.25000000")
    }
}
