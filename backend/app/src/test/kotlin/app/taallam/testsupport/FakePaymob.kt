package app.taallam.testsupport

import com.sun.net.httpserver.HttpServer
import java.net.InetSocketAddress
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger

/** Stands in for Paymob's Intention API on localhost, so the real adapter is exercised over HTTP in tests. */
object FakePaymob {
    const val HMAC_SECRET = "test-paymob-hmac"
    val requests = CopyOnWriteArrayList<Pair<String, String>>()
    private val counter = AtomicInteger()

    val server: HttpServer by lazy {
        HttpServer.create(InetSocketAddress("127.0.0.1", 0), 0).apply {
            createContext("/v1/intention/") { ex ->
                requests += (ex.requestHeaders.getFirst("Authorization") ?: "") to String(ex.requestBody.readAllBytes())
                val bytes = """{"id":"pi_test_${counter.incrementAndGet()}","client_secret":"egy_csk_test_${counter.get()}"}""".toByteArray()
                ex.responseHeaders.add("Content-Type", "application/json")
                ex.sendResponseHeaders(201, bytes.size.toLong())
                ex.responseBody.use { it.write(bytes) }
            }
            start()
        }
    }

    val baseUrl: String get() = "http://127.0.0.1:${server.address.port}"
}
