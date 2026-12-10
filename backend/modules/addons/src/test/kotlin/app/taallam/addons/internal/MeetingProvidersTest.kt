package app.taallam.addons.internal

import com.sun.net.httpserver.HttpServer
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.AfterEach
import org.junit.jupiter.api.Test
import tools.jackson.databind.json.JsonMapper
import java.net.InetSocketAddress
import java.time.Instant
import java.util.Base64
import java.util.concurrent.CopyOnWriteArrayList

/** The Zoom adapter against a local stand-in for Zoom's API: what it sends, and what it does with refusals. */
class MeetingProvidersTest {
    private data class Seen(val method: String, val path: String, val query: String?, val auth: String?, val body: String)

    private val seen = CopyOnWriteArrayList<Seen>()
    private var answers: (Seen) -> Pair<Int, String> = { 500 to "" }
    private val server = HttpServer.create(InetSocketAddress("127.0.0.1", 0), 0).apply {
        createContext("/") { x ->
            val r = Seen(x.requestMethod, x.requestURI.path, x.requestURI.rawQuery, x.requestHeaders.getFirst("Authorization"), x.requestBody.readBytes().decodeToString())
            seen += r
            val (status, text) = answers(r)
            val bytes = text.toByteArray()
            x.responseHeaders.add("Content-Type", "application/json")
            x.sendResponseHeaders(status, if (bytes.isEmpty()) -1 else bytes.size.toLong())
            if (bytes.isNotEmpty()) x.responseBody.write(bytes)
            x.close()
        }
        start()
    }
    private val base = "http://127.0.0.1:${server.address.port}"
    private val json = JsonMapper.builder().build()
    private val zoom = ZoomProvider("acc/1", "id", "key", json, oauthUrl = base, apiUrl = "$base/v2")
    private val request = MeetingRequest("رياضيات", Instant.parse("2026-12-13T06:00:00Z"), 45, "Africa/Cairo")

    @AfterEach
    fun stop() = server.stop(0)

    @Test
    fun `creates a meeting with a waiting room and removes it`() {
        answers = { r ->
            when {
                r.path == "/oauth/token" -> 200 to """{"access_token":"tok"}"""
                r.method == "POST" -> 201 to """{"id":8123456789,"join_url":"https://zoom.test/j/8","start_url":"https://zoom.test/s/8"}"""
                else -> 204 to ""
            }
        }
        assertThat(zoom.create(request)).isEqualTo(Meeting("8123456789", "https://zoom.test/j/8", "https://zoom.test/s/8"))
        zoom.cancel("8123456789")

        val (login, create, _, delete) = seen
        assertThat(login.query).isEqualTo("grant_type=account_credentials&account_id=acc%2F1")
        assertThat(login.auth).isEqualTo("Basic " + Base64.getEncoder().encodeToString("id:key".toByteArray()))
        assertThat(create.path to create.auth).isEqualTo("/v2/users/me/meetings" to "Bearer tok")
        val body = json.readTree(create.body)
        assertThat(body.get("topic").asString()).isEqualTo("رياضيات")
        assertThat(body.get("start_time").asString()).isEqualTo("2026-12-13T06:00:00Z")
        assertThat(body.get("settings").get("waiting_room").asBoolean()).isTrue()
        assertThat(body.get("settings").get("join_before_host").asBoolean()).isFalse()
        assertThat(delete.method to delete.path).isEqualTo("DELETE" to "/v2/meetings/8123456789")
    }

    @Test
    fun `refusals become provider errors, and a meeting already gone counts as removed`() {
        answers = { 401 to "{}" }
        assertThatThrownBy { zoom.create(request) }.isInstanceOf(MeetingProviderException::class.java).hasMessageContaining("credentials")
        answers = { r -> if (r.path == "/oauth/token") 200 to """{"access_token":"tok"}""" else if (r.method == "POST") 429 to "{}" else 404 to "{}" }
        assertThatThrownBy { zoom.create(request) }.isInstanceOf(MeetingProviderException::class.java).hasMessageContaining("429")
        zoom.cancel("1")
    }

    @Test
    fun `a Jitsi room has a long random name`() {
        val rooms = List(20) { JitsiProvider("https://meet.test/").create(request) }
        assertThat(rooms.map { it.joinUrl }.toSet()).hasSize(20)
        assertThat(rooms).allMatch { it.ref == null && it.joinUrl.matches(Regex("https://meet\\.test/taallam-[A-Za-z0-9_-]{24}")) }
    }
}
