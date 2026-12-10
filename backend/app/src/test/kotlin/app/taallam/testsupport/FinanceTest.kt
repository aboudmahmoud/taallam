package app.taallam.testsupport

import tools.jackson.databind.JsonNode
import java.time.LocalDate
import java.util.UUID

/** A school whose G1 fee structure (tuition 30,000.00 + books 1,500.00 EGP, 40/30/30) is ready to assign. */
data class FeeSetup(
    val s: School,
    val tuitionItem: String,
    val booksItem: String,
    val structureId: String,
    val planId: String,
    val dueDates: List<LocalDate>,
)

abstract class FinanceTest : SchoolTest() {
    protected fun money(minor: Long) = mapOf("amountMinor" to minor, "currency" to "EGP")

    protected fun key() = UUID.randomUUID().toString()

    protected fun feeSchool(code: String, ownerPhone: String, today: LocalDate = schoolToday()): FeeSetup {
        provision(code, ownerPhone)
        val (token, _) = loginOtp(code, ownerPhone)
        val s = setupSchool(token, yearStart = today.minusDays(60), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val tuition = call("POST", "/api/v1/fee-items", mapOf("code" to "TUI", "name" to mapOf("ar" to "مصروفات دراسية", "en" to "Tuition"), "kind" to "TUITION"), token)
            .expect(201).get("id").asString()
        val books = call("POST", "/api/v1/fee-items", mapOf("code" to "BOOKS", "name" to mapOf("ar" to "كتب", "en" to "Books"), "kind" to "BOOKS"), token)
            .expect(201).get("id").asString()
        val dues = listOf(today.minusDays(10), today.plusDays(3), today.plusDays(60))
        val structure = call(
            "POST", "/api/v1/fee-structures",
            mapOf(
                "academicYearId" to s.yearId, "gradeNodeId" to s.grades.getValue("G1"), "name" to mapOf("ar" to "مصروفات الصف الأول"), "currency" to "EGP",
                "lines" to listOf(mapOf("feeItemId" to tuition, "amount" to money(3_000_000)), mapOf("feeItemId" to books, "amount" to money(150_000))),
                "installmentPlans" to listOf(
                    mapOf(
                        "name" to mapOf("ar" to "ثلاثة أقساط"), "isDefault" to true,
                        "installments" to listOf(mapOf("dueOn" to dues[0], "sharePct" to 40), mapOf("dueOn" to dues[1], "sharePct" to 30), mapOf("dueOn" to dues[2], "sharePct" to 30)),
                    ),
                ),
            ),
            token,
        ).expect(201)
        return FeeSetup(s, tuition, books, structure.get("id").asString(), structure.get("installmentPlans").get(0).get("id").asString(), dues)
    }

    /** Assigns the structure through the background job and returns its result. */
    protected fun assign(f: FeeSetup, studentIds: List<String> = emptyList(), classIds: List<String> = emptyList()): JsonNode {
        val res = call(
            "POST", "/api/v1/fee-structures/${f.structureId}/assign",
            mapOf("installmentPlanId" to f.planId, "studentIds" to studentIds, "classIds" to classIds), f.s.token, mapOf("Idempotency-Key" to key()),
        )
        val job = res.expect(202)
        return awaitJob(f.s.token, job.get("id").asString()).get("result")
    }

    protected fun invoicesOf(token: String, studentId: String): List<JsonNode> =
        call("GET", "/api/v1/invoices?studentId=$studentId", token = token).expect(200).get("items").values().toList().sortedBy { it.get("dueOn").asString() }

    protected fun pay(token: String, body: Map<String, Any?>, idempotencyKey: String = key()) =
        call("POST", "/api/v1/payments", body, token, mapOf("Idempotency-Key" to idempotencyKey))

    protected fun guardian(token: String, studentId: String, phone: String, name: String = "ولي الأمر") =
        call("POST", "/api/v1/students/$studentId/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to name), "phone" to phone), "relation" to "FATHER", "isPrimary" to true), token)
            .expect(201)
}
