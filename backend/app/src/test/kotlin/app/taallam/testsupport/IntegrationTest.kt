package app.taallam.testsupport

import app.taallam.identity.OtpSender
import app.taallam.notification.PushGateway
import app.taallam.notification.PushMessage
import app.taallam.notification.SendResult
import app.taallam.notification.SmsGateway
import app.taallam.platform.outbox.DelayedEventRelay
import app.taallam.platform.outbox.OutboxRelay
import app.taallam.tenancy.ProvisionTenant
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.domain.InstitutionType
import app.taallam.tenancy.domain.TenantSettings
import app.taallam.kernel.LocalizedText
import app.taallam.platform.crypto.FieldEncryptor
import com.nimbusds.jose.jwk.Curve
import com.nimbusds.jose.jwk.gen.ECKeyGenerator
import io.zonky.test.db.postgres.embedded.EmbeddedPostgres
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.boot.test.context.SpringBootTest
import org.springframework.boot.test.context.TestConfiguration
import org.springframework.boot.test.web.server.LocalServerPort
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Import
import org.springframework.context.annotation.Primary
import org.springframework.test.context.DynamicPropertyRegistry
import org.springframework.test.context.DynamicPropertySource
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.time.Instant
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CopyOnWriteArrayList

/** Captures one-time codes instead of sending them. */
class CapturingOtpSender : OtpSender {
    val codes = ConcurrentHashMap<String, String>()
    override fun send(destination: String, code: String, purpose: String, locale: String) {
        codes[destination] = code
    }
}

/** Records push messages instead of sending them. */
class RecordingPushGateway : PushGateway {
    val sent = CopyOnWriteArrayList<PushMessage>()

    override fun send(message: PushMessage): SendResult {
        sent += message
        return SendResult.Sent("test", "msg-${sent.size}")
    }
}

/** Records SMS (number, text) instead of sending them. */
class RecordingSmsGateway : SmsGateway {
    val sent = CopyOnWriteArrayList<Pair<String, String>>()

    override fun send(phoneE164: String, text: String): SendResult {
        sent += phoneE164 to text
        return SendResult.Sent("test", "sms-${sent.size}")
    }
}

@TestConfiguration(proxyBeanMethods = false)
class TestBeans {
    @Bean
    @Primary
    fun capturingOtpSender() = CapturingOtpSender()

    @Bean
    @Primary
    fun recordingPushGateway() = RecordingPushGateway()

    @Bean
    @Primary
    fun recordingSmsGateway() = RecordingSmsGateway()

    @Bean
    fun fakeMeetings() = FakeMeetings()

    @Bean
    fun fakeAi() = FakeAi()
}

/**
 * Boots the whole application against a real PostgreSQL (embedded, no Docker needed). Flyway runs as the superuser;
 * the application connects as `taallam_app`, which cannot bypass row-level security.
 */
@SpringBootTest(
    webEnvironment = SpringBootTest.WebEnvironment.RANDOM_PORT,
    properties = [
        "taallam.outbox.poll-interval-ms=3600000",
        "taallam.delayed-events.poll-interval-ms=3600000",
        "taallam.notification.sweep-interval-ms=3600000",
        "taallam.exams.auto-submit-interval-ms=3600000",
        "taallam.finance.daily-cron=-",
        "taallam.platform.metering-cron=-",
        "taallam.nursery.sweep-interval-ms=3600000",
        "taallam.addons.canteen.sweep-initial-ms=3600000",
    ],
)
@Import(TestBeans::class)
abstract class IntegrationTest {
    @LocalServerPort
    protected var port: Int = 0

    @Autowired protected lateinit var tenancy: TenancyApi
    @Autowired protected lateinit var relay: OutboxRelay
    @Autowired protected lateinit var otp: CapturingOtpSender
    @Autowired protected lateinit var json: JsonMapper
    @Autowired protected lateinit var delayedRelay: DelayedEventRelay
    @Autowired protected lateinit var pushes: RecordingPushGateway
    @Autowired protected lateinit var sms: RecordingSmsGateway

    /** Releases delayed events due at [at] and delivers every outbox event. */
    protected fun releaseDelayed(at: Instant): Int = delayedRelay.releaseDue(at).also { while (relay.relayOnce() > 0) { /* drain */ } }

    /** Waits for an asynchronous effect (notification dispatch) to become true. */
    protected fun eventually(timeoutMs: Long = 10_000, check: () -> Boolean) {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (!check()) {
            if (System.currentTimeMillis() > deadline) error("condition not met within ${timeoutMs}ms")
            Thread.sleep(50)
        }
    }

    private val http = HttpClient.newHttpClient()

    data class Response(val status: Int, val body: JsonNode?, val raw: String)

    protected fun call(method: String, path: String, body: Any? = null, token: String? = null, headers: Map<String, String> = emptyMap()): Response {
        val b = HttpRequest.newBuilder(URI.create("http://localhost:$port$path"))
            .header("Content-Type", "application/json")
            .header("Accept-Language", "en")
        token?.let { b.header("Authorization", "Bearer $it") }
        headers.forEach { (k, v) -> b.header(k, v) }
        val publisher = if (body == null) HttpRequest.BodyPublishers.noBody() else HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))
        val res = http.send(b.method(method, publisher).build(), HttpResponse.BodyHandlers.ofString())
        val parsed = res.body().takeIf { it.isNotBlank() }?.let { runCatching { json.readTree(it) }.getOrNull() }
        return Response(res.statusCode(), parsed, res.body())
    }

    /** Asserts the status and returns the body, failing with the response text otherwise. */
    protected fun Response.expect(status: Int): JsonNode {
        check(this.status == status) { "expected $status but got ${this.status}: $raw" }
        return body ?: json.readTree("null")
    }

    /** Uploads [content] through the ticket flow (POST /files, PUT content) and returns the READY file id. */
    protected fun upload(token: String, fileName: String, mime: String, content: ByteArray, purpose: String = "IMPORT"): String {
        val ticket = call("POST", "/api/v1/files", mapOf("fileName" to fileName, "mime" to mime, "size" to content.size, "purpose" to purpose), token).expect(201)
        val put = HttpRequest.newBuilder(URI.create(ticket.get("uploadUrl").asString()))
            .header("Authorization", "Bearer $token").header("Content-Type", mime)
            .PUT(HttpRequest.BodyPublishers.ofByteArray(content)).build()
        val res = http.send(put, HttpResponse.BodyHandlers.ofString())
        check(res.statusCode() == 200) { "upload failed: ${res.statusCode()} ${res.body()}" }
        return ticket.get("fileId").asString()
    }

    /** Polls a job until it finishes and returns it. */
    protected fun awaitJob(token: String, jobId: String, timeoutMs: Long = 60_000): JsonNode {
        val deadline = System.currentTimeMillis() + timeoutMs
        while (System.currentTimeMillis() < deadline) {
            val job = call("GET", "/api/v1/jobs/$jobId", token = token).expect(200)
            if (job.get("status").asString() in setOf("SUCCEEDED", "FAILED", "CANCELLED")) return job
            Thread.sleep(100)
        }
        error("job $jobId did not finish in ${timeoutMs}ms")
    }

    protected fun getBytes(path: String, token: String): Pair<Int, ByteArray> {
        val req = HttpRequest.newBuilder(URI.create("http://localhost:$port$path")).header("Authorization", "Bearer $token").GET().build()
        val res = http.send(req, HttpResponse.BodyHandlers.ofByteArray())
        return res.statusCode() to res.body()
    }

    /** The tenant's school day (Africa/Cairo); the test JVM runs in UTC, whose date differs between 22:00 and 24:00 UTC. */
    protected fun schoolToday(): java.time.LocalDate = java.time.LocalDate.now(java.time.ZoneId.of("Africa/Cairo"))

    protected fun branchId(token: String): String = call("GET", "/api/v1/branches", token = token).expect(200).get(0).get("id").asString()

    /** Provisions a tenant (idempotent per code), delivers its events, and returns the tenant id. */
    protected fun provision(code: String, ownerPhone: String, type: InstitutionType = InstitutionType.SCHOOL) =
        tenancy.findTenantIdByCode(code) ?: tenancy.provision(
            ProvisionTenant(
                code = code, name = LocalizedText("مدرسة $code", "School $code"), institutionType = type, settings = TenantSettings(),
                planKey = "standard", ownerName = "Owner $code", ownerPhone = ownerPhone, ownerEmail = null, firstBranchName = LocalizedText("الفرع الرئيسي", "Main branch"),
            ),
        ).id.also { while (relay.relayOnce() > 0) { /* drain */ } }

    /** Logs in by phone OTP and returns (accessToken, refreshToken). */
    protected fun loginOtp(tenantCode: String, phone: String): Pair<String, String> {
        val req = call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to tenantCode, "destination" to phone))
        check(req.status == 202) { "otp request failed: ${req.raw}" }
        val code = otp.codes.getValue(phone)
        val tok = call("POST", "/api/v1/auth/token", mapOf("grantType" to "otp", "tenantCode" to tenantCode, "challengeId" to req.body!!.get("challengeId").asString(), "code" to code))
        check(tok.status == 200) { "token failed: ${tok.raw}" }
        return tok.body!!.get("accessToken").asString() to tok.body.get("refreshToken").asString()
    }

    companion object {
        private val pg: EmbeddedPostgres by lazy { EmbeddedPostgres.builder().start() }
        const val APP_PASSWORD = "app-test-password"

        /** Refreshes the planner's statistics after a bulk load, as autovacuum does on a live server. */
        fun analyze() = pg.postgresDatabase.connection.use { c -> c.createStatement().use { it.execute("analyze") } }

        /** One signing key and field key for every instance started by the tests (a second instance must accept the first's tokens). */
        private val TEST_JWK: String = ECKeyGenerator(Curve.P_256).keyID("integration-tests").generate().toJSONString()
        private val TEST_FIELD_KEY: String = FieldEncryptor.generateKey()

        /** The settings of the test application; also used to start extra instances on the same database. */
        fun sharedProperties(): Map<String, String> {
            val url = "jdbc:postgresql://localhost:${pg.port}/postgres"
            return linkedMapOf(
                "spring.datasource.url" to url,
                "spring.datasource.username" to "taallam_app",
                "spring.datasource.password" to APP_PASSWORD,
                "spring.flyway.url" to url,
                "spring.flyway.user" to "postgres",
                "spring.flyway.password" to "postgres",
                "spring.flyway.placeholders.app_db_password" to APP_PASSWORD,
                "taallam.security.jwt.jwk" to TEST_JWK,
                "taallam.security.field-key" to TEST_FIELD_KEY,
                "taallam.finance.paymob.base-url" to FakePaymob.baseUrl,
                "taallam.finance.paymob.secret-key" to "test-paymob-secret",
                "taallam.finance.paymob.public-key" to "egy_pk_test",
                "taallam.finance.paymob.hmac-secret" to FakePaymob.HMAC_SECRET,
                "taallam.finance.paymob.card-integration-id" to "4097558",
                "taallam.documents.chromium-path" to (CHROMIUM ?: ""),
            )
        }

        @JvmStatic
        @DynamicPropertySource
        fun database(registry: DynamicPropertyRegistry) {
            sharedProperties().forEach { (k, v) -> registry.add(k) { v } }
        }

        /** A local Chrome/Chromium/Edge for PDF tests (TAALLAM_TEST_CHROMIUM, or a usual install path); null skips them. */
        val CHROMIUM: String? = (listOfNotNull(System.getenv("TAALLAM_TEST_CHROMIUM")) + listOf(
            "C:/Program Files/Google/Chrome/Application/chrome.exe",
            "C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe",
            "/usr/bin/google-chrome", "/usr/bin/chromium", "/usr/bin/chromium-browser",
            "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome",
        )).firstOrNull { java.io.File(it).canExecute() }
    }
}
