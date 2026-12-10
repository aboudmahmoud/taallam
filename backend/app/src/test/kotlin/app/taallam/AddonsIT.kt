package app.taallam

import app.taallam.testsupport.AddonTest
import app.taallam.testsupport.FakeMeetings
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Assumptions.assumeTrue
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.YearMonth
import java.time.ZoneId
import java.time.temporal.TemporalAdjusters
import java.util.concurrent.Callable
import java.util.concurrent.Executors

/** AT-12.x transport: only the bus's driver posts positions; a family sees its own stop, its arrival time, and one alert. */
class TransportIT : AddonTest() {
    @Test
    fun `families follow their own bus and stop only`() {
        val a = addonSchool("ad-bus", 1201, "transport")
        val driver = createStaff(a.s, "السائق سعيد", "+201012010009")
        val role = call("POST", "/api/v1/roles", mapOf("key" to "bus-driver", "name" to name("سائق"), "permissions" to listOf("addons:transport:view", "addons:transport:drive")), a.owner).expect(201)
        val user = call("GET", "/api/v1/staff/$driver", token = a.owner).expect(200).get("userId").asString()
        call("POST", "/api/v1/users/$user/role-assignments", mapOf("roleId" to role.get("id").asString(), "scopeType" to "BRANCH", "scopeId" to a.s.branchId), a.owner).expect(201)
        val (drive, _) = loginOtp(a.code, "+201012010009")

        fun stop(n: String, lat: Double, vararg students: String) = mapOf("name" to n, "lat" to lat, "lng" to 31.25, "studentIds" to students.toList())
        val body = mapOf("name" to name("خط مصر الجديدة"), "vehiclePlate" to "أ ب ج 123", "driverStaffId" to driver, "capacity" to 2, "stops" to listOf(stop("ميدان روكسي", 30.09, a.other), stop("شارع الثورة", 30.10, a.pupil)))
        assertThat(code(call("POST", "/api/v1/addons/transport/routes", body + ("capacity" to 1), a.owner))).isEqualTo("bus-full")
        val route = call("POST", "/api/v1/addons/transport/routes", body, a.owner).expect(201)
        val routeId = route.get("id").asString()
        assertThat(code(call("POST", "/api/v1/addons/transport/routes", body + ("name" to name("خط آخر")), a.owner))).isEqualTo("student-has-route")

        val seen = call("GET", "/api/v1/addons/transport/routes", token = a.parent).expect(200).values().single()
        assertThat(seen.get("stops").values().map { it.get("name").asString() }).containsExactly("شارع الثورة")
        assertThat(seen.toString()).doesNotContain(a.other)

        assertThat(code(call("POST", "/api/v1/addons/transport/routes/$routeId/trips", mapOf("direction" to "TO_SCHOOL"), a.owner))).isEqualTo("not-the-driver")
        val trip = call("POST", "/api/v1/addons/transport/routes/$routeId/trips", mapOf("direction" to "TO_SCHOOL"), drive).expect(201).get("id").asString()
        assertThat(call("POST", "/api/v1/addons/transport/routes/$routeId/trips", mapOf("direction" to "TO_SCHOOL"), drive).expect(201).get("id").asString()).isEqualTo(trip)
        val positions = "/api/v1/addons/transport/trips/$trip/positions"
        fun at(lat: Double, seconds: Long) = mapOf("lat" to lat, "lng" to 31.25, "speedKmh" to 30, "at" to Instant.now().plusSeconds(seconds).toString())
        assertThat(call("POST", positions, listOf(at(30.09, 0)), a.parent).status).isEqualTo(403)
        val first = listOf(at(30.05, -20), at(30.0901, 0))
        assertThat(call("POST", positions, first, drive).status).isEqualTo(204)
        assertThat(call("POST", positions, first, drive).status).isEqualTo(204) // a resend changes nothing

        // The first stop was reached; the second, 1.1 km on, is a few minutes away.
        val live = call("GET", positions, token = a.parent).expect(200)
        val stopId = seen.get("stops").get(0).get("id").asString()
        assertThat(live.get("etas").values().single().get("stopId").asString()).isEqualTo(stopId)
        val eta = Instant.parse(live.get("etas").get(0).get("eta").asString())
        assertThat(eta).isAfter(Instant.now()).isBefore(Instant.now().plusSeconds(300))
        eventually { inbox(a.parent).any { it.toString().contains("شارع الثورة") } }
        call("POST", positions, listOf(at(30.095, 1)), drive)
        assertThat(inbox(a.parent)).hasSize(1)

        call("POST", "/api/v1/addons/transport/trips/$trip/end", emptyMap<String, Any>(), drive).expect(200)
        assertThat(code(call("POST", positions, listOf(at(30.1, 2)), drive))).isEqualTo("trip-ended")
        assertThat(call("GET", positions, token = a.parent).expect(200).get("etas").values()).isEmpty()

        // Switched off: the endpoints are closed.
        tenants.setFlags(tenancy.findTenantIdByCode(a.code)!!, mapOf("transport" to false))
        assertThat(call("GET", "/api/v1/addons/transport/routes", token = a.owner).status).isEqualTo(404)
    }
}

/** AT-12.x library: a copy is lent once, a late return is invoiced, families see their own loans. */
class LibraryIT : AddonTest() {
    @Autowired lateinit var jdbc: org.springframework.jdbc.core.JdbcTemplate
    @Autowired lateinit var tx: app.taallam.platform.persistence.TenantTransactions

    @Test
    fun `a late return is fined through an invoice`() {
        val a = addonSchool("ad-lib", 1202, "library")
        call("PUT", "/api/v1/addons/library/settings", mapOf("finePerDay" to money(200), "maxLoans" to 1), a.owner).expect(200)
        call("POST", "/api/v1/addons/library/items", mapOf("title" to "رحلة إلى المريخ", "authors" to listOf("هدى علي"), "language" to "ar", "copies" to listOf(mapOf("barcode" to "L-1"), mapOf("barcode" to "L-2"))), a.owner).expect(201)
        assertThat(code(call("POST", "/api/v1/addons/library/items", mapOf("title" to "كتاب", "copies" to listOf(mapOf("barcode" to "L-1"))), a.owner))).isEqualTo("barcode-used")
        assertThat(call("GET", "/api/v1/addons/library/items?q=${java.net.URLEncoder.encode("المريخ", Charsets.UTF_8)}", token = a.parent).expect(200).get("items").values()).hasSize(1)

        fun lend(barcode: String, who: String) = call("POST", "/api/v1/addons/library/loans", mapOf("itemCopyBarcode" to barcode, "borrowerId" to who, "dueOn" to a.today.plusDays(7)), a.owner)
        val loan = lend("L-1", a.pupil).expect(201).get("id").asString()
        assertThat(code(lend("L-1", a.other))).isEqualTo("copy-not-available")
        assertThat(code(lend("L-2", a.pupil))).isEqualTo("too-many-loans")
        assertThat(lend("L-2", java.util.UUID.randomUUID().toString()).status).isEqualTo(404)
        assertThat(call("POST", "/api/v1/addons/library/loans", emptyMap<String, Any>(), a.parent).status).isEqualTo(403)
        assertThat(call("GET", "/api/v1/addons/library/loans?borrowerId=${a.other}", token = a.parent).expect(200).values()).isEmpty()

        // Three days late.
        tx.asSystem(tenancy.findTenantIdByCode(a.code)!!) { jdbc.update("update addon_library.loan set loaned_on = ?, due_on = ?", a.today.minusDays(10), a.today.minusDays(3)) }
        assertThat(call("GET", "/api/v1/addons/library/loans?overdue=true", token = a.owner).expect(200).values().single().get("overdueDays").asInt()).isEqualTo(3)
        val back = call("POST", "/api/v1/addons/library/loans/$loan/return", token = a.owner).expect(200)
        assertThat(minor(back.get("fine"))).isEqualTo(600)
        call("POST", "/api/v1/addons/library/loans/$loan/return", token = a.owner).expect(200) // repeated: no second fine
        val invoice = invoicesOf(a.parent, a.pupil).single()
        assertThat(minor(invoice.get("balance"))).isEqualTo(600)
        assertThat(invoice.get("id").asString()).isEqualTo(back.get("invoiceId").asString())
        lend("L-1", a.other).expect(201)
    }

    @Test
    fun `the catalogue and products can be imported`() {
        val a = addonSchool("ad-import", 1212, "library", "inventory")
        fun run(entity: String, csv: String): tools.jackson.databind.JsonNode {
            val file = upload(a.owner, "data.csv", "text/csv", ("﻿" + csv).toByteArray())
            val job = call("POST", "/api/v1/imports", mapOf("entity" to entity, "fileId" to file, "dryRun" to false), a.owner).expect(202)
            return awaitJob(a.owner, job.get("id").asString())
        }
        val books = run("LIBRARY_ITEMS", "title,authors,isbn,language,barcode\nعلوم,منى,978977,ar,B-1\nعلوم,منى,978977,ar,B-2\nتاريخ,,,ar,B-3\n")
        assertThat(books.get("status").asString()).withFailMessage(books.toString()).isEqualTo("SUCCEEDED")
        val items = call("GET", "/api/v1/addons/library/items", token = a.owner).expect(200).get("items").values()
        assertThat(items.map { it.get("title").asString() to it.get("copies").size() }).containsExactlyInAnyOrder("علوم" to 2, "تاريخ" to 1)
        val goods = run("PRODUCTS", "sku,name_ar,name_en,category,price,barcode,stock,reorder_level,allergens\nP1,عصير,Juice,FOOD,12.50,,30,5,\n")
        assertThat(goods.get("status").asString()).withFailMessage(goods.toString()).isEqualTo("SUCCEEDED")
        val p = call("GET", "/api/v1/addons/inventory/products", token = a.owner).expect(200).values().single()
        assertThat(minor(p.get("price")) to p.get("stock").asInt()).isEqualTo(1250L to 30)
    }
}

/** AT-12.x inventory and POS: stock never goes negative, a sale is a receipt in the cashier's shift or an invoice. */
class InventoryPosIT : AddonTest() {
    @Test
    fun `sales move stock and money together`() {
        val a = addonSchool("ad-pos", 1203, "inventory")
        val uniform = product(a, "UNI-12", 35_000, 5, "UNIFORM")
        fun sale(qty: Int, extra: Map<String, Any?> = emptyMap(), k: String = key()) =
            call("POST", "/api/v1/addons/pos/sales", mapOf("lines" to listOf(mapOf("productId" to uniform, "quantity" to qty)), "method" to "CASH") + extra, a.owner, idem(k))
        fun stock() = call("GET", "/api/v1/addons/inventory/products", token = a.owner).expect(200).values().single().get("stock").asInt()

        assertThat(code(sale(1))).isEqualTo("shift-required")
        assertThat(stock()).isEqualTo(5)
        val shift = openShift(a, a.owner)
        val k = key()
        val sold = sale(2, mapOf("studentId" to a.pupil), k).expect(201)
        assertThat(sold.get("receiptNumber").asString()).matches("S-.+-${a.today.year}-000001")
        assertThat(sale(2, mapOf("studentId" to a.pupil), k).expect(201).get("id").asString()).isEqualTo(sold.get("id").asString())
        assertThat(stock()).isEqualTo(3)
        assertThat(code(sale(4))).isEqualTo("out-of-stock")
        assertThat(code(sale(1, mapOf("lines" to listOf(mapOf("productId" to uniform, "quantity" to 1, "unitPrice" to money(1))))))).isEqualTo("price-changed")

        // Two tills sell the last pieces at once: only one gets them.
        val pool = Executors.newFixedThreadPool(2)
        val statuses = pool.invokeAll(List(2) { Callable { sale(2).status } }).map { it.get() }
        pool.shutdown()
        assertThat(statuses).containsExactlyInAnyOrder(201, 422)
        assertThat(stock()).isEqualTo(1)

        // On account: an invoice for the family instead of cash.
        val onAccount = sale(1, mapOf("studentId" to a.pupil, "chargeToLedger" to true)).expect(201)
        assertThat(minor(invoicesOf(a.parent, a.pupil).single().get("balance"))).isEqualTo(35_000)
        call("POST", "/api/v1/addons/pos/sales/${onAccount.get("id").asString()}/void", mapOf("reason" to "خطأ"), a.owner).expect(200)
        assertThat(stock()).isEqualTo(1)

        // Voiding the first sale gives back the goods and the cash: 2 sales of 2 → 1 left in the drawer.
        call("POST", "/api/v1/addons/pos/sales/${sold.get("id").asString()}/void", mapOf("reason" to "مقاس خطأ"), a.owner).expect(200)
        assertThat(stock()).isEqualTo(3)
        val report = call("GET", "/api/v1/finance/reports/daily-collections?from=${a.today}&to=${a.today}", token = a.owner).expect(200)
        assertThat(report.get("totals").get("gross").asLong()).isEqualTo(70_000)
        val closed = call("POST", "/api/v1/cashier-shifts/$shift/close", mapOf("denominations" to listOf(mapOf("valueMinor" to 10_000, "count" to 7))), a.owner).expect(200)
        assertThat(minor(closed.get("expectedCash"))).isEqualTo(70_000)
        assertThat(minor(closed.get("variance"))).isZero()
        assertThat(call("GET", "/api/v1/addons/pos/sales", token = a.parent).status).isEqualTo(403)
    }
}

/** AT-12.x HR and payroll: nobody approves their own leave, the yearly balance holds, payroll deducts unpaid leave only. */
class LeavePayrollIT : AddonTest() {
    @Test
    fun `approved leave reaches payroll`() {
        val a = addonSchool("ad-hr", 1204, "hr")
        val (teacher, teacherToken) = staffWith(a, "+201012040009", "أ. منى", "teacher", "ASSIGNMENTS")
        val (_, manager) = staffWith(a, "+201012040008", "مدير الفرع", "branch-manager")
        call("POST", "/api/v1/staff/$teacher/contracts", mapOf("kind" to "FULL_TIME", "startsOn" to a.today.minusMonths(3), "payBasis" to "MONTHLY", "monthlySalary" to money(900_000)), a.owner).expect(201)
        fun ask(kind: String, from: LocalDate, to: LocalDate, token: String = teacherToken) = call("POST", "/api/v1/addons/hr/leave-requests", mapOf("kind" to kind, "from" to from, "to" to to), token)
        fun review(id: String, decision: String, token: String) = call("POST", "/api/v1/addons/hr/leave-requests/$id/review", mapOf("decision" to decision, "comment" to "تم"), token)

        val month = YearMonth.from(a.today)
        val unpaid = ask("UNPAID", month.atDay(1), month.atDay(3)).expect(201).get("id").asString()
        assertThat(code(ask("SICK", month.atDay(3), month.atDay(5)))).isEqualTo("leave-overlaps")
        assertThat(review(unpaid, "APPROVE", teacherToken).status).isEqualTo(403)
        assertThat(review(unpaid, "APPROVE", manager).expect(200).get("status").asString()).isEqualTo("APPROVED")
        assertThat(code(review(unpaid, "REJECT", manager))).isEqualTo("already-decided")
        assertThat(inbox(teacherToken).single().toString()).contains("تمت الموافقة")

        // Sunday to Thursday next month: five working days of the yearly 21, then more than what is left.
        val sunday = month.plusMonths(1).atDay(1).with(TemporalAdjusters.firstInMonth(DayOfWeek.SUNDAY))
        val annual = ask("ANNUAL", sunday, sunday.plusDays(6)).expect(201)
        assertThat(annual.get("workingDays").asInt()).isEqualTo(5)
        assertThat(code(ask("ANNUAL", sunday.plusDays(7), sunday.plusDays(40)))).isIn("leave-balance", "no-working-days")
        call("POST", "/api/v1/addons/hr/leave-requests/${annual.get("id").asString()}/cancel", token = teacherToken).expect(200)
        assertThat(call("GET", "/api/v1/addons/hr/leave-balance?year=${sunday.year}", token = teacherToken).expect(200).get("pending").asInt()).isZero()

        // The manager's own request waits for someone else, and the teacher sees only their own.
        val own = ask("SICK", sunday, sunday, manager).expect(201).get("id").asString()
        assertThat(code(review(own, "APPROVE", manager))).isEqualTo("self-approval")
        assertThat(call("GET", "/api/v1/addons/hr/leave-requests", token = teacherToken).expect(200).values()).allMatch { it.get("mine").asBoolean() }

        val run = call("POST", "/api/v1/payroll-runs", mapOf("period" to month.toString(), "branchId" to a.s.branchId), a.owner).expect(201)
        val line = run.get("lines").values().single { it.get("staffId").asString() == teacher }
        assertThat(minor(line.get("deductions"))).isEqualTo(90_000) // 3 of 30 days
        assertThat(minor(line.get("net"))).isEqualTo(810_000)
    }
}

/** AT-12.x canteen: the wallet is credited by a paid invoice, and balance, daily limit, allergies and family blocks stop a purchase. */
class CanteenIT : AddonTest() {
    @Test
    fun `a prepaid wallet with limits and allergies`() {
        val a = addonSchool("ad-canteen", 1205, "canteen", "inventory")
        val juice = product(a, "JUICE", 1_000, 50)
        val peanuts = product(a, "PEANUT-BAR", 1_500, 50, allergens = listOf("فول سوداني"))
        val chips = product(a, "CHIPS", 500, 50)
        call("PUT", "/api/v1/students/${a.pupil}/medical", mapOf("allergies" to "Peanuts"), a.owner).expect(200)
        val qr = call("GET", "/api/v1/students/${a.pupil}/id-card", token = a.owner).expect(200).get("qrPayload").asString()
        val wallet = "/api/v1/addons/canteen/wallets/${a.pupil}"
        fun buy(product: String, qty: Int = 1, k: String = key()) =
            call("POST", "/api/v1/addons/canteen/purchases", mapOf("studentQr" to qr, "lines" to listOf(mapOf("productId" to product, "quantity" to qty))), a.owner, idem(k))
        fun balance() = minor(call("GET", wallet, token = a.parent).expect(200).get("balance"))

        assertThat(code(buy(juice))).isEqualTo("insufficient-balance")
        assertThat(call("GET", "/api/v1/addons/canteen/wallets/${a.other}", token = a.parent).status).isEqualTo(404)

        // Asked twice: the second replaces the first. Nothing is credited until the invoice is paid.
        call("POST", "$wallet/top-ups", mapOf("amount" to money(9_000)), a.parent).expect(201)
        val topUp = call("POST", "$wallet/top-ups", mapOf("amount" to money(5_000)), a.parent).expect(201)
        assertThat(balance()).isZero()
        assertThat(invoicesOf(a.parent, a.pupil).filter { it.get("status").asString() != "VOID" }).hasSize(1)
        openShift(a, a.owner)
        val paid = pay(a.owner, mapOf("studentId" to a.pupil, "method" to "CASH", "amount" to money(5_000), "allocations" to listOf(mapOf("invoiceId" to topUp.get("invoiceId").asString(), "amount" to money(5_000))))).expect(201)
        drain()
        assertThat(balance()).isEqualTo(5_000)

        val blocked = buy(peanuts)
        assertThat(blocked.status).isEqualTo(422)
        assertThat(code(blocked)).isEqualTo("allergy-block")
        call("PATCH", wallet, mapOf("dailyLimit" to money(2_500), "blockedProductIds" to listOf(chips)), a.parent, mapOf("Content-Type" to "application/merge-patch+json")).expect(200)
        assertThat(code(buy(chips))).isEqualTo("product-blocked")
        val k = key()
        val bought = buy(juice, 2, k).expect(201)
        assertThat(minor(bought.get("balance"))).isEqualTo(3_000)
        assertThat(buy(juice, 2, k).expect(201).get("saleId").asString()).isEqualTo(bought.get("saleId").asString())
        assertThat(code(buy(juice))).isEqualTo("daily-limit")
        assertThat(balance()).isEqualTo(3_000)
        val view = call("GET", wallet, token = a.parent).expect(200)
        assertThat(view.get("recent").get(0).get("items").get(0).asString()).isEqualTo("JUICE ×2")
        assertThat(view.get("allergies").values().map { it.asString() }).containsExactly("Peanuts")

        call("POST", "/api/v1/addons/canteen/purchases/${bought.get("saleId").asString()}/void", mapOf("reason" to "خطأ"), a.owner).expect(200)
        assertThat(balance()).isEqualTo(5_000)

        // The limit comes off with null; two sellers cannot spend the same money.
        call("PATCH", wallet, mapOf("dailyLimit" to null), a.parent, mapOf("Content-Type" to "application/merge-patch+json")).expect(200)
        val pool = Executors.newFixedThreadPool(2)
        assertThat(pool.invokeAll(List(2) { Callable { buy(juice, 3).status } }).map { it.get() }).containsExactlyInAnyOrder(201, 422)
        pool.shutdown()
        assertThat(balance()).isEqualTo(2_000)
        eventually { inbox(a.parent).any { it.toString().contains("20.00 EGP") } }

        // Cash at the canteen is credited at once, and the same request twice counts once.
        val dk = key()
        repeat(2) { call("POST", "$wallet/deposits", mapOf("amount" to money(1_000), "method" to "CASH"), a.owner, idem(dk)).expect(201) }
        assertThat(balance()).isEqualTo(3_000)

        // The top-up payment is taken back by a second person: so is the credit.
        val (_, manager) = staffWith(a, "+201012050008", "مدير الفرع", "branch-manager")
        val r = call("POST", "/api/v1/payments/${paid.get("id").asString()}/reversals", mapOf("kind" to "REFUND", "amount" to money(5_000), "reason" to "رد المبلغ"), a.owner, idem()).expect(201)
        call("POST", "/api/v1/payment-reversals/${r.get("id").asString()}/review", mapOf("decision" to "APPROVE"), manager).expect(200)
        drain()
        assertThat(balance()).isEqualTo(-2_000)
    }
}

/** AT-12.x events: the guardian's yes issues the invoice, the last seat goes once, a withdrawn yes cancels it. */
class EventsIT : AddonTest() {
    @Test
    fun `consent and fee for a trip`() {
        val a = addonSchool("ad-events", 1206, "events")
        val starts = Instant.now().plusSeconds(7 * 86_400)
        val body = mapOf(
            "kind" to "TRIP", "title" to name("رحلة القناطر", "Delta trip"), "startsAt" to starts, "fee" to money(25_000), "capacity" to 1, "consentDeadline" to starts.minusSeconds(86_400),
            "audienceClassIds" to listOf(a.s.classes.getValue("G1-A")),
        )
        val event = call("POST", "/api/v1/addons/events", body, a.owner).expect(201)
        assertThat(event.get("requiresConsent").asBoolean()).isTrue()
        val id = event.get("id").asString()
        eventually { inbox(a.parent).any { it.toString().contains("رحلة القناطر") } }
        assertThat(call("GET", "/api/v1/addons/events", token = a.parent).expect(200).values().single().get("eligibleStudentIds").values().map { it.asString() }).containsExactly(a.pupil)

        fun answer(student: String, yes: Boolean, token: String = a.parent) = call("POST", "/api/v1/addons/events/$id/consents", mapOf("studentId" to student, "consent" to yes), token)
        assertThat(answer(a.other, true).status).isEqualTo(404)
        val yes = answer(a.pupil, true).expect(201)
        assertThat(minor(invoicesOf(a.parent, a.pupil).single().get("balance"))).isEqualTo(25_000)
        assertThat(answer(a.pupil, true).expect(201).get("invoiceId").asString()).isEqualTo(yes.get("invoiceId").asString())
        assertThat(call("GET", "/api/v1/addons/events", token = a.parent).expect(200).get(0).get("seatsLeft").asInt()).isZero()

        // Another child of the class: no seat left, until the first family changes its mind.
        val second = createStudent(a.s, "يوسف كريم").also { enroll(a.s, it, "G1-A", a.today.minusDays(10)) }
        guardian(a.owner, second, "+201012060002", "والد يوسف")
        val (parent2, _) = loginOtp(a.code, "+201012060002")
        assertThat(code(answer(second, true, parent2))).isEqualTo("event-full")
        answer(a.pupil, false).expect(201)
        assertThat(invoicesOf(a.parent, a.pupil).single().get("status").asString()).isEqualTo("VOID")
        answer(second, true, parent2).expect(201)

        // Once paid, only the school can take it back.
        openShift(a, a.owner)
        pay(a.owner, mapOf("studentId" to second, "method" to "CASH", "amount" to money(25_000))).expect(201)
        assertThat(code(answer(second, false, parent2))).isEqualTo("event-paid")
        val consents = call("GET", "/api/v1/addons/events/$id/consents", token = a.owner).expect(200).values()
        assertThat(consents.map { it.get("studentId").asString() to it.get("consent").asBoolean() }).containsExactlyInAnyOrder(a.pupil to false, second to true)
        assertThat(call("GET", "/api/v1/addons/events/$id/consents", token = a.parent).status).isEqualTo(403)
        call("POST", "/api/v1/addons/events/$id/cancel", mapOf("reason" to "الطقس"), a.owner).expect(200)
        assertThat(call("GET", "/api/v1/payment-reversals?status=REQUESTED", token = a.owner).expect(200).values()).hasSize(1)
    }
}

/** AT-12.x certificates: printed with a code anyone can check, until it is revoked. */
class CertificatesIT : AddonTest() {
    @Test
    fun `issued certificates can be verified by anyone`() {
        assumeTrue(CHROMIUM != null, "needs a Chromium browser")
        val a = addonSchool("ad-cert", 1207, "certificates")
        assertThat(code(call("POST", "/api/v1/addons/certificates/templates", mapOf("title" to name("شهادة تقدير"), "body" to "بدون اسم"), a.owner))).isEqualTo("name-placeholder-required")
        val template = call(
            "POST", "/api/v1/addons/certificates/templates",
            mapOf("title" to name("شهادة تقدير", "Certificate of merit"), "body" to "تشهد {{institution}} أن الطالبة {{name}} تفوقت في {{subject}}.", "locale" to "ar", "signatory" to "مديرة المدرسة"), a.owner,
        ).expect(201).get("id").asString()
        val job = call("POST", "/api/v1/addons/certificates", mapOf("templateId" to template, "recipientIds" to listOf(a.pupil, a.other), "fields" to mapOf("subject" to "<b>العلوم</b>")), a.owner).expect(202)
        val done = awaitJob(a.owner, job.get("id").asString())
        assertThat(done.get("status").asString()).withFailMessage(done.toString()).isEqualTo("SUCCEEDED")

        val mine = call("GET", "/api/v1/addons/certificates", token = a.parent).expect(200).values().single()
        val certificate = mine.get("code").asString()
        val file = mine.get("fileId").asString()
        val link = call("GET", "/api/v1/files/$file", token = a.parent).expect(200)
        assertThat(link.toString()).contains("certificate-")
        val others = call("GET", "/api/v1/addons/certificates?holderId=${a.other}", token = a.owner).expect(200).values().single()
        assertThat(call("GET", "/api/v1/files/${others.get("fileId").asString()}", token = a.parent).status).isIn(403, 404)

        val public = call("GET", "/api/v1/public/certificates/$certificate").expect(200)
        assertThat(public.get("valid").asBoolean()).isTrue()
        assertThat(public.get("holderName").asString()).isEqualTo("ليلى أحمد")
        assertThat(public.propertyNames()).containsExactlyInAnyOrder("valid", "holderName", "title", "issuedOn", "institution")
        assertThat(call("GET", "/api/v1/public/certificates/${a.code}-AAAAAAAAAAAAAAAA").expect(200).toString()).isEqualTo("""{"valid":false}""")
        assertThat(call("GET", "/api/v1/public/certificates/nobody").expect(200).get("valid").asBoolean()).isFalse()
        call("POST", "/api/v1/addons/certificates/${mine.get("id").asString()}/revoke", mapOf("reason" to "خطأ في الاسم"), a.owner).expect(200)
        assertThat(call("GET", "/api/v1/public/certificates/$certificate").expect(200).get("valid").asBoolean()).isFalse()
    }
}

/** AT-12.x forms: one answer per person, and an anonymous answer leads back to nobody. */
class FormsIT : AddonTest() {
    @Autowired lateinit var jdbc: org.springframework.jdbc.core.JdbcTemplate
    @Autowired lateinit var tx: app.taallam.platform.persistence.TenantTransactions

    @Test
    fun `anonymous survey and named form`() {
        val a = addonSchool("ad-forms", 1208, "forms")
        val fields = listOf(
            mapOf("key" to "score", "type" to "RATING", "label" to name("تقييمك", "Your rating"), "required" to true),
            mapOf("key" to "how", "type" to "SINGLE", "label" to name("كيف عرفتنا"), "options" to listOf(name("صديق", "A friend"), name("إعلان", "An ad"))),
            mapOf("key" to "note", "type" to "TEXTAREA", "label" to name("ملاحظات")),
        )
        val survey = call("POST", "/api/v1/addons/forms", mapOf("kind" to "SURVEY", "title" to name("رضا أولياء الأمور"), "anonymous" to true, "audience" to listOf("PARENT"), "fields" to fields), a.owner).expect(201).get("id").asString()
        fun answer(form: String, token: String, answers: Map<String, Any?>) = call("POST", "/api/v1/addons/forms/$form/responses", mapOf("answers" to answers), token)
        assertThat(code(answer(survey, a.parent, mapOf("how" to 0)))).isEqualTo("required")
        assertThat(code(answer(survey, a.parent, mapOf("score" to 9)))).isEqualTo("invalid-answer")
        answer(survey, a.parent, mapOf("score" to 5, "how" to 0, "note" to "شكرًا", "extra" to "x")).expect(201)
        assertThat(code(answer(survey, a.parent, mapOf("score" to 1)))).isEqualTo("already-answered")
        assertThat(call("GET", "/api/v1/addons/forms/$survey/responses", token = a.parent).status).isEqualTo(403)
        assertThat(code(call("GET", "/api/v1/addons/forms/$survey/responses", token = a.owner))).isEqualTo("too-few-responses")

        // Nothing stored names the parent.
        val parentUser = call("GET", "/api/v1/auth/me", token = a.parent).expect(200).get("user").get("id").asString()
        val stored = tx.asSystem(tenancy.findTenantIdByCode(a.code)!!) {
            jdbc.queryForList("select * from addon_forms.response").toString() + jdbc.queryForList("select * from addon_forms.participation") +
                jdbc.queryForList("select * from audit.audit_event where action like 'forms.response%'")
        }
        assertThat(stored).contains("شكرًا").doesNotContain(parentUser).doesNotContain("extra")

        (2..5).forEach { i ->
            val child = createStudent(a.s, "طفل $i").also { enroll(a.s, it, "G1-B", a.today.minusDays(5)) }
            guardian(a.owner, child, "+20101208000$i", "ولي أمر $i")
            answer(survey, loginOtp(a.code, "+20101208000$i").first, mapOf("score" to 3, "how" to 1)).expect(201)
        }
        val report = call("GET", "/api/v1/addons/forms/$survey/responses", token = a.owner).expect(200)
        assertThat(report.get("rows").values()).hasSize(5)
        assertThat(report.get("columns").values().map { it.get("key").asString() }).containsExactly("score", "how", "note")
        assertThat(report.get("totals").get("score").asDouble()).isEqualTo(3.4)
        assertThat(report.get("rows").values().map { it.get("how").asString() }).contains("A friend", "An ad")
        assertThat(getBytes("/api/v1/addons/forms/$survey/responses?format=XLSX", a.owner).second.take(2)).containsExactly('P'.code.toByte(), 'K'.code.toByte())

        // A named form shows who answered; once closed it takes no more answers.
        val form = call("POST", "/api/v1/addons/forms", mapOf("title" to name("تحديث البيانات"), "fields" to fields), a.owner).expect(201).get("id").asString()
        answer(form, a.parent, mapOf("score" to 4)).expect(201)
        assertThat(call("GET", "/api/v1/addons/forms/$form/responses", token = a.owner).expect(200).get("rows").get(0).get("_name").asString()).isEqualTo("والدة ليلى")
        call("POST", "/api/v1/addons/forms/$form/close", token = a.owner).expect(200)
        assertThat(code(answer(form, a.owner, mapOf("score" to 4)))).isEqualTo("form-closed")
    }
}

/** AT-12.x live classes: the teacher opens a meeting for a real lesson; the class sees the join link and never the host link. */
class LiveClassIT : AddonTest() {
    @Autowired lateinit var meetings: FakeMeetings

    @Test
    fun `live class for a lesson and for a tutoring session`() {
        val a = addonSchool("ad-live", 1209, "liveclass", "tutoring")
        val (teacher, teacherToken) = staffWith(a, "+201012090009", "أ. سلوى", "teacher", "ASSIGNMENTS")
        val (_, stranger) = staffWith(a, "+201012090008", "أ. عمر", "teacher", "ASSIGNMENTS")
        val math = a.s.subjects.getValue("MATH")
        val klass = a.s.classes.getValue("G1-A")
        call("POST", "/api/v1/teaching-assignments", mapOf("academicYearId" to a.s.yearId, "teacherId" to teacher, "subjectId" to math, "classSectionId" to klass, "validFrom" to a.today.minusDays(30)), a.owner).expect(201)
        val template = call("POST", "/api/v1/period-templates", mapOf("branchId" to a.s.branchId, "name" to name("اليوم"), "slots" to listOf(mapOf("dayOfWeek" to 7, "periodNo" to 1, "startsAt" to "08:00", "endsAt" to "08:45"))), a.owner).expect(201)
        val timetable = call(
            "POST", "/api/v1/timetables",
            mapOf("branchId" to a.s.branchId, "academicYearId" to a.s.yearId, "periodTemplateId" to template.get("id").asString(), "effectiveFrom" to a.today.minusDays(30)), a.owner,
        ).expect(201).get("id").asString()
        call("POST", "/api/v1/timetables/$timetable/entries", mapOf("periodSlotId" to template.get("slots").get(0).get("id").asString(), "classSectionId" to klass, "subjectId" to math, "teacherId" to teacher), a.owner).expect(201)
        call("POST", "/api/v1/timetables/$timetable/publish", token = a.owner).expect(200)
        val entry = call("GET", "/api/v1/timetables/$timetable/entries", token = a.owner).expect(200).get(0).get("id").asString()

        val sunday = LocalDateTime.of(a.today.with(TemporalAdjusters.next(DayOfWeek.SUNDAY)), java.time.LocalTime.of(8, 0)).atZone(ZoneId.of("Africa/Cairo")).toInstant()
        fun create(token: String, at: Instant = sunday, provider: String = "ZOOM", extra: Map<String, Any?> = mapOf("timetableEntryId" to entry)) =
            call("POST", "/api/v1/addons/live-classes", mapOf("provider" to provider, "startsAt" to at, "durationMinutes" to 45) + extra, token)
        assertThat(code(create(teacherToken, provider = "TEAMS"))).isEqualTo("provider-not-configured")
        assertThat(code(create(teacherToken, sunday.plusSeconds(86_400)))).isEqualTo("no-lesson-that-day")
        assertThat(create(stranger).status).isEqualTo(404)
        assertThat(create(a.parent).status).isEqualTo(403)
        val before = meetings.created.size
        val live = create(teacherToken).expect(201)
        assertThat(live.get("hostUrl").asString()).startsWith("https://zoom.test/s/")
        assertThat(code(create(teacherToken))).isEqualTo("live-class-exists")
        assertThat(meetings.created.size).isEqualTo(before + 1)
        assertThat(meetings.created.last().title).contains("G1 A")

        val seen = call("GET", "/api/v1/addons/live-classes", token = a.parent).expect(200).get("items").values().single()
        assertThat(seen.get("joinUrl").asString()).startsWith("https://zoom.test/j/")
        assertThat(seen.has("hostUrl")).isFalse()
        assertThat(call("GET", "/api/v1/addons/live-classes", token = stranger).expect(200).get("items").values()).isEmpty()
        assertThat(inbox(a.parent).any { it.toString().contains("حصة مباشرة") }).isTrue()

        val offering = call(
            "POST", "/api/v1/tutoring/offerings",
            mapOf("branchId" to a.s.branchId, "subjectId" to math, "teacherId" to teacher, "title" to name("مراجعة"), "pricing" to "PER_SESSION", "price" to money(10_000), "capacity" to 5), a.owner,
        ).expect(201).get("id").asString()
        val start = Instant.now().plusSeconds(86_400)
        val session = call("POST", "/api/v1/tutoring/offerings/$offering/sessions", listOf(mapOf("startsAt" to start, "endsAt" to start.plusSeconds(3_600))), a.owner).expect(201).get(0).get("id").asString()
        val online = create(a.owner, start, extra = mapOf("tutoringSessionId" to session)).expect(201)
        assertThat(online.get("title").get("ar").asString()).isEqualTo("مراجعة")
        assertThat(call("GET", "/api/v1/addons/live-classes", token = a.parent).expect(200).get("items").values()).hasSize(1)

        assertThat(call("DELETE", "/api/v1/addons/live-classes/${live.get("id").asString()}", token = teacherToken).status).isEqualTo(204)
        assertThat(meetings.cancelled).hasSize(1)
        assertThat(call("GET", "/api/v1/addons/live-classes", token = a.parent).expect(200).get("items").values()).isEmpty()
    }
}
