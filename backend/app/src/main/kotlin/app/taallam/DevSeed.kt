package app.taallam

import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty
import org.springframework.boot.context.event.ApplicationReadyEvent
import org.springframework.context.event.EventListener
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper

/**
 * With `taallam.demo-data=true` (the development server, or a stage server): creates the demonstration institutions of [DemoData] once the server answers.
 * In the stage mode one tap signs in to them; otherwise sign in by phone, and the code is on the screen (beta) or in the log.
 */
@Component
@ConditionalOnProperty("taallam.demo-data", havingValue = "true")
class DevSeed(private val tenancy: TenancyApi, private val identity: IdentityApi, private val signup: IdentitySignup, private val tx: TenantTransactions, private val json: JsonMapper) {
    private val log = LoggerFactory.getLogger(javaClass)

    @EventListener
    fun seed(ready: ApplicationReadyEvent) {
        val port = ready.applicationContext.environment.getProperty("local.server.port") ?: return
        try {
            DemoData(tenancy, identity, signup, tx, json, "http://localhost:$port").seed()
        } catch (e: Exception) {
            // The server is still useful without the demo data; a half-filled institution needs a fresh database.
            log.error("The demo data is not complete", e)
        }
    }
}
