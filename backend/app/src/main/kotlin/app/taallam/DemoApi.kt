package app.taallam

import app.taallam.kernel.LocalizedText
import org.slf4j.LoggerFactory
import tools.jackson.databind.JsonNode
import tools.jackson.databind.node.ObjectNode
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.util.UUID

/** The server's own public API, as the demonstration data uses it. [session] opens one for a user without a code. */
internal class DemoApi(
    private val baseUrl: String, private val json: JsonMapper, val zone: ZoneId, val pause: () -> Unit, private val session: (String, UUID) -> String,
) {
    private val http = HttpClient.newHttpClient()

    fun tokenOf(tenantCode: String, user: String) = session(tenantCode, UUID.fromString(user))

    fun get(token: String, path: String) = call("GET", path, token, null, emptyMap())
    fun put(token: String, path: String, body: Any, headers: Map<String, String> = emptyMap()) = call("PUT", path, token, body, headers)
    fun patch(token: String, path: String, body: Any, headers: Map<String, String> = emptyMap()) = call("PATCH", path, token, body, headers)
    fun post(token: String, path: String, body: Any, idempotent: Boolean = false, headers: Map<String, String> = emptyMap()) =
        call("POST", path, token, body, if (idempotent) headers + ("Idempotency-Key" to UUID.randomUUID().toString()) else headers)

    private fun call(method: String, path: String, token: String, body: Any?, headers: Map<String, String>): JsonNode {
        val publisher = if (body == null) HttpRequest.BodyPublishers.noBody() else HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))
        val request = HttpRequest.newBuilder(URI.create("$baseUrl/api/v1$path")).method(method, publisher)
            .header("Authorization", "Bearer $token").header("Content-Type", "application/json")
        headers.forEach { (k, v) -> request.header(k, v) }
        val response = http.send(request.build(), HttpResponse.BodyHandlers.ofString())
        check(response.statusCode() in 200..299) { "$method $path answered ${response.statusCode()}: ${response.body()}" }
        return if (response.body().isBlank()) json.createObjectNode() else json.readTree(response.body())
    }

    /** Waits for a background job; its result. */
    fun await(token: String, job: String): JsonNode {
        repeat(600) {
            val j = get(token, "/jobs/$job")
            when (j.get("status").asString()) {
                "SUCCEEDED" -> return j
                "FAILED" -> error("Job failed: $j")
            }
            Thread.sleep(100)
        }
        error("Job $job did not finish")
    }
}

/**
 * One demonstration institution. It is filled part by part: a part that fails is written down in [problems] and in the
 * log, and the rest goes on, so one broken corner never leaves the whole institution empty.
 */
internal abstract class DemoPlace(protected val api: DemoApi, private val code: String, val owner: String) {
    private val log = LoggerFactory.getLogger(javaClass)
    val problems = mutableListOf<String>()

    protected val today: LocalDate = LocalDate.now(api.zone)
    protected val now: Instant = Instant.now()

    val branch = api.get(owner, "/branches").values().first().id()
    private val activeYear = api.get(owner, "/academic-years?branchId=$branch").values().first { it.get("status").asString() == "ACTIVE" }
    val year = activeYear.id()

    /** When this institution's history starts: up to two months ago, inside the year. */
    protected val start: LocalDate = maxOf(LocalDate.parse(activeYear.get("startsOn").asString()), today.minusDays(60))
    val nodes = flat(api.get(owner, "/structure/nodes?branchId=$branch")).associate { it.get("code").asString() to it.id() }
    val classes = api.get(owner, "/classes?academicYearId=$year").values().associateBy { it.get("code").asString() }
    val subjects = api.get(owner, "/subjects").values().associate { it.get("code").asString() to it.id() }
    private val roles = api.get(owner, "/roles").values().associate { it.get("key").asString() to it.id() }.toMutableMap()

    abstract fun fill()

    protected fun part(name: String, block: () -> Unit) {
        try {
            block()
        } catch (e: Exception) {
            problems += "$name: ${e.message}"
            log.warn("Demo institution '{}': '{}' is not filled in: {}", code, name, e.message)
        }
    }

    /** Conversations are filled in at any hour of the day: the hours the institution chose are lifted meanwhile and put back. */
    protected fun anyHourChat(block: () -> Unit) {
        val policy = get(owner, "/chat/policy")
        fun save(body: JsonNode) = put(owner, "/chat/policy", body, version(get(owner, "/chat/policy")))
        val open = policy.deepCopy() as ObjectNode
        open.remove("quietHours")
        open.get("rules").values().forEach { (it as ObjectNode).remove(listOf("fromTime", "toTime")) }
        save(open)
        try {
            block()
        } finally {
            save(policy)
        }
    }

    // ── people ──

    fun role(key: String) = roles.getValue(key)

    protected fun newRole(key: String, name: LocalizedText, vararg permissions: String) {
        roles[key] = post(owner, "/roles", mapOf("key" to key, "name" to name, "permissions" to permissions.toList())).id()
    }

    fun student(ar: String, en: String, birth: LocalDate, classCode: String?, female: Boolean = false): String {
        val id = post(owner, "/students", mapOf("branchId" to branch, "fullName" to text(ar, en), "birthDate" to birth, "gender" to if (female) "FEMALE" else "MALE")).id()
        if (classCode != null) post(owner, "/students/$id/enrollments", mapOf("academicYearId" to year, "classSectionId" to classes.getValue(classCode).id(), "enrolledOn" to start))
        return id
    }

    fun guardian(student: String, ar: String, en: String, phone: String, relation: String) =
        post(owner, "/students/$student/guardians", mapOf("guardian" to mapOf("fullName" to text(ar, en), "phone" to phone), "relation" to relation, "isPrimary" to true))

    fun staff(ar: String, en: String, phone: String, title: String, role: String, subjects: List<String> = emptyList()): String {
        val id = post(
            owner, "/staff",
            mapOf("branchId" to branch, "fullName" to text(ar, en), "phone" to phone, "jobTitle" to title, "teachables" to subjects.map { mapOf("subjectId" to this.subjects.getValue(it)) }),
        ).id()
        val assigned = role == "teacher"
        post(owner, "/users/${staffUser(id)}/role-assignments", mapOf("roleId" to role(role), "scopeType" to if (assigned) "ASSIGNMENTS" else "BRANCH", "scopeId" to if (assigned) id else branch))
        return id
    }

    fun staffUser(staff: String): String = get(owner, "/staff/$staff").get("userId").asString()

    /** Every student has an account already; with a phone they sign in from the student app. */
    fun studentPhone(student: String, phone: String) {
        api.patch(owner, "/users/${studentUser(student)}", mapOf("phone" to phone))
    }

    fun studentUser(student: String): String = get(owner, "/students/$student").get("userId").asString()

    fun userOf(phone: String): String = get(owner, "/users?q=${phone.removePrefix("+")}").get("items").values().first { it.get("phone")?.asString() == phone }.id()

    fun signIn(user: String) = api.tokenOf(code, user)

    // ── the API ──

    protected fun get(token: String, path: String) = api.get(token, path)
    protected fun post(token: String, path: String, body: Any = emptyMap<String, Any>(), idempotent: Boolean = false, headers: Map<String, String> = emptyMap()) =
        api.post(token, path, body, idempotent, headers)
    protected fun put(token: String, path: String, body: Any, headers: Map<String, String> = emptyMap()) = api.put(token, path, body, headers)
    protected fun await(job: JsonNode) = api.await(owner, job.id())
    protected fun version(node: JsonNode) = mapOf("If-Match" to "\"${node.get("version").asLong()}\"")

    /** Waits until something an event brings about is there. */
    protected fun <T : Any> eventually(what: String, find: () -> T?): T {
        repeat(100) {
            find()?.let { return it }
            api.pause()
        }
        error("$what did not arrive")
    }

    // ── values ──

    protected fun JsonNode.id(): String = get("id").asString()
    protected fun text(ar: String, en: String) = LocalizedText(ar, en)
    protected fun money(minor: Long) = mapOf("amountMinor" to minor, "currency" to "EGP")
    protected fun at(day: LocalDate, time: String): Instant = day.atTime(LocalTime.parse(time)).atZone(api.zone).toInstant()
    protected fun schoolDay(d: LocalDate) = d.dayOfWeek != DayOfWeek.FRIDAY && d.dayOfWeek != DayOfWeek.SATURDAY
    protected fun nextSchoolDay(from: LocalDate) = generateSequence(from) { it.plusDays(1) }.first(::schoolDay)

    /** Text as the editor stores it: one paragraph a line, and `$…$` is an equation. */
    protected fun doc(text: String): Map<String, Any> = mapOf(
        "type" to "doc",
        "content" to text.lines().map { line ->
            mapOf(
                "type" to "paragraph",
                "content" to line.split('$').mapIndexedNotNull { i, part ->
                    if (part.isEmpty()) null else if (i % 2 == 1) mapOf("type" to "mathInline", "attrs" to mapOf("latex" to part)) else mapOf("type" to "text", "text" to part)
                },
            )
        },
    )

    private fun flat(n: JsonNode): List<JsonNode> = n.values().flatMap { listOf(it) + (it.get("children")?.let(::flat) ?: emptyList()) }
}
