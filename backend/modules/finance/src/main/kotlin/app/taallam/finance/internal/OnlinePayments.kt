package app.taallam.finance.internal

import app.taallam.identity.IdentityApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.sql.Timestamp
import java.time.Duration
import java.time.Instant
import java.util.UUID

data class OnlineBody(
    val invoiceIds: List<UUID>,
    val amount: MoneyDto? = null,
    val gateway: String,
    val method: String? = null,
    val returnUrl: String,
)

data class GatewayInfo(val key: String, val methods: List<String>)

data class OnlineSession(val paymentId: UUID, val redirectUrl: String?, val referenceCode: String?, val expiresAt: Instant)

@Configuration(proxyBeanMethods = false)
class GatewayConfig {
    /** Each gateway is enabled only when its credentials are configured (environment variables in deployments). */
    @Bean
    fun paymentGateways(
        @Value("\${taallam.finance.paymob.base-url:https://accept.paymob.com}") paymobUrl: String,
        @Value("\${taallam.finance.paymob.secret-key:}") paymobSecret: String,
        @Value("\${taallam.finance.paymob.public-key:}") paymobPublic: String,
        @Value("\${taallam.finance.paymob.hmac-secret:}") paymobHmac: String,
        @Value("\${taallam.finance.paymob.card-integration-id:0}") paymobCard: Long,
        @Value("\${taallam.finance.paymob.wallet-integration-id:0}") paymobWallet: Long,
        @Value("\${taallam.finance.fawry.base-url:https://atfawry.fawrystaging.com}") fawryUrl: String,
        @Value("\${taallam.finance.fawry.merchant-code:}") fawryMerchant: String,
        @Value("\${taallam.finance.fawry.secure-key:}") fawryKey: String,
        extra: org.springframework.beans.factory.ObjectProvider<PaymentGateway>,
        json: JsonMapper,
    ): PaymentGateways {
        val list = mutableListOf<PaymentGateway>()
        if (paymobSecret.isNotBlank() && paymobHmac.isNotBlank()) {
            val ids = buildMap { if (paymobCard > 0) put("CARD", paymobCard); if (paymobWallet > 0) put("WALLET", paymobWallet) }
            list += PaymobGateway(paymobUrl, paymobSecret, paymobPublic, paymobHmac, ids, json)
        }
        if (fawryMerchant.isNotBlank() && fawryKey.isNotBlank()) list += FawryGateway(fawryUrl, fawryMerchant, fawryKey, json)
        list += extra.orderedStream().toList()
        return PaymentGateways(list)
    }
}

/** Online payment by guardians (R20.3): a PENDING payment until the gateway's signed notification posts it. */
@Service
class OnlinePayments(
    private val gateways: PaymentGateways,
    private val payments: PaymentRepository,
    private val invoices: InvoiceRepository,
    private val service: PaymentService,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val identity: IdentityApi,
    private val tx: TenantTransactions,
    private val jdbc: JdbcTemplate,
    private val audit: AuditTrail,
    @Value("\${taallam.finance.public-base-url:http://localhost:8080}") private val publicBaseUrl: String,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Transactional
    /** The gateways this deployment has credentials for, so apps offer only what can work. */
    fun gateways(): List<GatewayInfo> = gateways.all().map { GatewayInfo(it.key, it.methods.sorted()) }

    fun start(b: OnlineBody, idempotencyKey: String?): OnlineSession {
        val key = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() } ?: throw DomainException("idempotency-key-required", "Send an Idempotency-Key header")
        payments.findByIdempotencyKey(key)?.let { p ->
            if (p.method != PaymentMethod.ONLINE && p.method != PaymentMethod.KIOSK) throw ConflictException("idempotency-key-reused", "This Idempotency-Key was used for another payment")
            return OnlineSession(p.id, p.checkoutUrl, p.reference, p.checkoutExpiresAt ?: calendar.now())
        }
        val gateway = gateways.find(b.gateway) ?: throw DomainException("gateway-unavailable", "Gateway ${b.gateway} is not enabled", mapOf("available" to gateways.keys))
        val method = b.method ?: "CARD"
        if (method !in setOf("CARD", "WALLET", "KIOSK")) throw DomainException("invalid-method", "Unknown method $method")
        if (!b.returnUrl.startsWith("https://") && !b.returnUrl.startsWith("http://localhost") && !b.returnUrl.startsWith("taallam://")) {
            throw DomainException("invalid-return-url", "returnUrl must be https")
        }
        if (b.invoiceIds.isEmpty()) throw DomainException("invoices-required", "Choose at least one invoice")
        val list = invoices.findAllById(b.invoiceIds.distinct()).filter { !it.isDeleted }
        if (list.size != b.invoiceIds.distinct().size) throw NotFoundException("Invoice", b.invoiceIds.first { id -> list.none { it.id == id } })
        val studentId = list.map { it.studentId }.distinct().singleOrNull() ?: throw DomainException("one-student", "Pay one student's invoices at a time")
        val branch = access.requireStudent(studentId)
        val currency = list.map { it.currency }.distinct().singleOrNull() ?: throw DomainException("currency-mismatch", "Invoices use different currencies")
        val outstanding = list.filter { it.status in UNPAID }.sumOf { it.balanceMinor }
        val amount = b.amount?.amountMinor ?: outstanding
        if (amount <= 0 || amount > outstanding || (b.amount != null && b.amount.currency != currency)) {
            throw DomainException("invalid-amount", "The amount must be positive and at most the outstanding balance", mapOf("outstanding" to MoneyDto.of(outstanding, currency)))
        }
        val user = TaallamContext.require().requireUser()
        val now = calendar.now()
        val expires = now.plus(if (method == "KIOSK") Duration.ofDays(3) else Duration.ofMinutes(30))
        val payment = Payment(studentId, branch, if (method == "KIOSK") PaymentMethod.KIOSK else PaymentMethod.ONLINE, amount, currency, now, key).apply {
            this.gateway = gateway.key
            invoiceIds = list.sortedBy { it.dueOn }.map { it.id }
            checkoutExpiresAt = expires
        }
        payments.save(payment)
        val merchantRef = payment.id.toString().replace("-", "")
        jdbc.update(
            "insert into finance.gateway_checkout(merchant_ref, gateway, tenant_id, payment_id, created_at) values (?, ?, ?, ?, ?)",
            merchantRef, gateway.key, currentTenant(), payment.id, Timestamp.from(now),
        )
        val contact = identity.contacts(listOf(user))[user]
        val session = try {
            gateway.checkout(
                CheckoutRequest(
                    merchantRef, amount, currency, method, b.returnUrl, "${publicBaseUrl.trimEnd('/')}/api/v1/payments/webhooks/${gateway.key}",
                    PayerInfo(contact?.displayName ?: "Guardian", contact?.phone, contact?.email), "Ta'allam fees", expires,
                ),
            )
        } catch (e: GatewayException) {
            throw DomainException("gateway-error", "The payment gateway is not available now; try again later")
        } catch (e: java.io.IOException) {
            log.warn("Gateway {} unreachable", gateway.key, e)
            throw DomainException("gateway-error", "The payment gateway is not available now; try again later")
        }
        payment.checkoutUrl = session.redirectUrl
        payment.reference = session.referenceCode
        payments.save(payment)
        audit.record("finance.payment.online-start", "Payment", payment.id, after = mapOf("gateway" to gateway.key, "amount" to amount))
        return OnlineSession(payment.id, session.redirectUrl, session.referenceCode, expires)
    }

    /**
     * Handles a gateway notification: verifies the signature (false → 401), routes it to its tenant, ignores redelivery and
     * posts the payment once. Returns false only for a bad signature or an unknown gateway.
     */
    fun webhook(gatewayKey: String, body: String, query: Map<String, String>, headers: Map<String, String>): Boolean {
        val gateway = gateways.find(gatewayKey) ?: return false
        val n = gateway.verify(body, query, headers) ?: return false
        val route = tx.newTransaction {
            jdbc.query(
                "select tenant_id, payment_id from finance.gateway_checkout where merchant_ref = ? and gateway = ?",
                { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }, n.merchantRef, gateway.key,
            ).firstOrNull()
        }
        if (route == null) {
            log.warn("Gateway {} notification for unknown reference", gateway.key)
            return true
        }
        val (tenantId, paymentId) = route
        tx.asSystem(tenantId) {
            val first = jdbc.update(
                "insert into finance.gateway_event(id, tenant_id, gateway, event_key, payment_id, received_at) values (?, ?, ?, ?, ?, ?) on conflict (gateway, event_key) do nothing",
                UUID.randomUUID(), tenantId, gateway.key, n.eventKey, paymentId, Timestamp.from(calendar.now()),
            ) == 1
            if (first) apply(paymentId, n, gateway.key)
        }
        return true
    }

    private fun apply(paymentId: UUID, n: GatewayNotification, gatewayKey: String) {
        val p = payments.lock(paymentId) ?: return
        if (n.pending || p.status == PaymentStatus.POSTED || p.status == PaymentStatus.PARTIALLY_REFUNDED || p.status == PaymentStatus.REVERSED) return
        if (!n.success) {
            p.status = PaymentStatus.FAILED
            p.gatewayTxnId = p.gatewayTxnId ?: n.transactionId
            payments.save(p)
            return
        }
        if (n.amountMinor != p.amountMinor || (n.currency != null && n.currency != p.currency)) {
            log.error("Gateway {} paid {} {} for payment {} of {} {}", gatewayKey, n.amountMinor, n.currency, p.id, p.amountMinor, p.currency)
            audit.record("finance.payment.amount-mismatch", "Payment", p.id, after = mapOf("paid" to n.amountMinor, "expected" to p.amountMinor))
            p.status = PaymentStatus.FAILED
            payments.save(p)
            return
        }
        p.gatewayTxnId = n.transactionId
        val open = invoices.lockOpenOfStudent(p.studentId).filter { it.currency == p.currency && it.balanceMinor > 0 }
        val ordered = open.sortedBy { inv -> p.invoiceIds.indexOf(inv.id).let { if (it < 0) Int.MAX_VALUE else it } }
        var left = p.amountMinor
        val plan = ordered.mapNotNull { inv ->
            if (left == 0L) return@mapNotNull null
            val take = minOf(left, inv.balanceMinor)
            left -= take
            inv to take
        }
        service.post(p, plan, null, null)
        audit.record("finance.payment.online-posted", "Payment", p.id, after = mapOf("gateway" to gatewayKey, "unallocated" to left))
    }

    /** PENDING checkouts a day past their expiry are marked FAILED (a late notification can still post them). */
    @Transactional
    fun expireStale(now: Instant): Int = jdbc.update(
        "update finance.payment set status = 'FAILED', updated_at = ? where status = 'PENDING' and checkout_expires_at < ?",
        Timestamp.from(now), Timestamp.from(now.minus(Duration.ofDays(1))),
    )
}
