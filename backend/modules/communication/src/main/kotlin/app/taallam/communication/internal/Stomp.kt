package app.taallam.communication.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.AccessDeniedProblem
import app.taallam.platform.security.Authz
import app.taallam.platform.security.ContextResolver
import app.taallam.platform.security.FeatureFlags
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Configuration
import org.springframework.context.event.EventListener
import org.springframework.messaging.Message
import org.springframework.messaging.MessageChannel
import org.springframework.messaging.MessageDeliveryException
import org.springframework.messaging.MessageHandler
import org.springframework.messaging.converter.JacksonJsonMessageConverter
import org.springframework.messaging.converter.MessageConverter
import org.springframework.messaging.handler.annotation.MessageExceptionHandler
import org.springframework.messaging.handler.annotation.MessageMapping
import org.springframework.messaging.handler.annotation.Payload
import org.springframework.messaging.simp.annotation.SendToUser
import org.springframework.messaging.simp.config.ChannelRegistration
import org.springframework.messaging.simp.config.MessageBrokerRegistry
import org.springframework.messaging.simp.stomp.StompCommand
import org.springframework.messaging.simp.stomp.StompHeaderAccessor
import org.springframework.messaging.support.ExecutorChannelInterceptor
import org.springframework.messaging.support.MessageHeaderAccessor
import org.springframework.scheduling.concurrent.ThreadPoolTaskScheduler
import org.springframework.security.oauth2.jwt.JwtDecoder
import org.springframework.security.oauth2.jwt.JwtException
import org.springframework.stereotype.Component
import org.springframework.stereotype.Controller
import org.springframework.web.socket.config.annotation.EnableWebSocketMessageBroker
import org.springframework.web.socket.config.annotation.StompEndpointRegistry
import org.springframework.web.socket.config.annotation.WebSocketMessageBrokerConfigurer
import org.springframework.web.socket.messaging.SessionDisconnectEvent
import tools.jackson.databind.json.JsonMapper
import java.security.Principal
import java.time.Clock
import java.time.Instant
import java.util.Locale
import java.util.UUID

/**
 * STOMP over a plain WebSocket at `/ws` (R23.3, ADR-0008/0019). Clients send to `/app/chat.send`, `/app/chat.read` and
 * `/app/chat.typing`, and subscribe to their own queues only: `/user/queue/chat` (messages, edits, receipts, typing,
 * conversation changes), `/user/queue/acks` and `/user/queue/errors`. Heartbeats every 10 s.
 */
@Configuration(proxyBeanMethods = false)
@EnableWebSocketMessageBroker
class StompConfig(
    private val auth: StompAuthInterceptor,
    private val json: JsonMapper,
    @Value("\${taallam.cors.allowed-origins:http://localhost:5173}") private val origins: List<String>,
) : WebSocketMessageBrokerConfigurer {
    private val heartbeats = ThreadPoolTaskScheduler().apply {
        poolSize = 1
        setThreadNamePrefix("stomp-heartbeat-")
        initialize()
    }

    override fun registerStompEndpoints(registry: StompEndpointRegistry) {
        registry.addEndpoint("/ws").setAllowedOriginPatterns(*origins.toTypedArray())
    }

    override fun configureMessageBroker(registry: MessageBrokerRegistry) {
        registry.setApplicationDestinationPrefixes("/app")
        registry.setUserDestinationPrefix("/user")
        registry.enableSimpleBroker("/queue").setHeartbeatValue(longArrayOf(10_000, 10_000)).setTaskScheduler(heartbeats)
    }

    /** Frames use the application's JSON mapper, so dates and Kotlin classes read and write exactly as over REST. */
    override fun configureMessageConverters(messageConverters: MutableList<MessageConverter>): Boolean {
        messageConverters += JacksonJsonMessageConverter(json)
        return false
    }

    override fun configureClientInboundChannel(registration: ChannelRegistration) {
        registration.interceptors(auth)
    }
}

/** The STOMP principal is the user id; the tenant and permissions travel in the session's [RequestContext]. */
data class StompUser(private val userId: String) : Principal {
    override fun getName() = userId
}

/**
 * Authenticates the CONNECT frame with the same access token as the REST API (`Authorization: Bearer …` native
 * header), resolves the role context exactly like the HTTP filter, and runs every inbound frame of the session in that
 * context. A frame after the token's expiry closes the session (the client reconnects with a fresh token).
 */
@Component
class StompAuthInterceptor(
    private val decoder: JwtDecoder,
    private val contexts: ContextResolver,
    private val presence: PresenceRegistry,
    private val features: FeatureFlags?,
    private val clock: Clock,
) : ExecutorChannelInterceptor {

    override fun preSend(message: Message<*>, channel: MessageChannel): Message<*> {
        val acc = MessageHeaderAccessor.getAccessor(message, StompHeaderAccessor::class.java) ?: return message
        when (acc.command) {
            StompCommand.CONNECT -> connect(acc)
            StompCommand.SUBSCRIBE -> {
                session(acc)
                val dest = acc.destination.orEmpty()
                if (dest !in OWN_QUEUES) throw MessageDeliveryException("forbidden-destination")
            }
            StompCommand.SEND -> session(acc)
            else -> Unit
        }
        return message
    }

    private fun connect(acc: StompHeaderAccessor) {
        val raw = acc.getFirstNativeHeader("Authorization")?.removePrefix("Bearer ")?.trim()
            ?: throw MessageDeliveryException("unauthenticated")
        val jwt = try {
            decoder.decode(raw)
        } catch (e: JwtException) {
            throw MessageDeliveryException("unauthenticated")
        }
        val tenant = jwt.getClaimAsString("tid")?.let(UUID::fromString) ?: throw MessageDeliveryException("unauthenticated")
        val user = UUID.fromString(jwt.subject)
        val assignment = jwt.getClaimAsString("ctx")?.let(UUID::fromString)
        val session = jwt.getClaimAsString("sid")?.let(UUID::fromString)
        val resolved = TaallamContext.runWith(RequestContext(tenant)) { contexts.resolve(tenant, user, assignment, session) }
            ?: throw MessageDeliveryException("unauthenticated")
        val lang = acc.getFirstNativeHeader("Accept-Language")
        val ctx = RequestContext(
            tenantId = tenant, userId = user, assignmentId = assignment, sessionId = session, permissions = resolved.permissions,
            scope = resolved.scope, locale = if (lang?.lowercase()?.startsWith("en") == true) Locale.ENGLISH else Locale.forLanguageTag("ar"),
            requestId = "ws-" + acc.sessionId,
        )
        TaallamContext.runWith(ctx) {
            if (features?.isEnabled("chat") == false) throw MessageDeliveryException("feature-disabled")
            if (!Authz.has("chat:conversation:view")) throw MessageDeliveryException("forbidden")
        }
        acc.sessionAttributes?.set(CONTEXT, ctx)
        acc.sessionAttributes?.set(EXPIRES, jwt.expiresAt ?: Instant.MAX)
        acc.user = StompUser(user.toString())
        presence.connected(acc.sessionId!!, tenant, user)
    }

    private fun session(acc: StompHeaderAccessor): RequestContext {
        val attrs = acc.sessionAttributes ?: throw MessageDeliveryException("unauthenticated")
        val ctx = attrs[CONTEXT] as? RequestContext ?: throw MessageDeliveryException("unauthenticated")
        val expires = attrs[EXPIRES] as? Instant ?: Instant.MIN
        if (!clock.instant().isBefore(expires)) throw MessageDeliveryException("token-expired")
        return ctx
    }

    /** Message handlers run on the channel's executor threads: give them the session's context there. */
    override fun beforeHandle(message: Message<*>, channel: MessageChannel, handler: MessageHandler): Message<*> {
        val ctx = StompHeaderAccessor.getSessionAttributes(message.headers)?.get(CONTEXT) as? RequestContext
        if (ctx != null) TaallamContext.set(ctx)
        return message
    }

    override fun afterMessageHandled(message: Message<*>, channel: MessageChannel, handler: MessageHandler, ex: Exception?) {
        TaallamContext.clear()
    }

    @EventListener
    fun onDisconnect(e: SessionDisconnectEvent) = presence.disconnected(e.sessionId)

    companion object {
        const val CONTEXT = "taallam.context"
        const val EXPIRES = "taallam.expires"
        val OWN_QUEUES = setOf("/user/queue/chat", "/user/queue/acks", "/user/queue/errors")
    }
}

data class TypingDto(val conversationId: UUID)

/** The STOMP side of chat: same rules and results as the REST endpoints. */
@Controller
class ChatStompController(private val chat: ChatService, private val json: JsonMapper) {
    private val log = LoggerFactory.getLogger(javaClass)

    @MessageMapping("chat.send")
    @SendToUser("/queue/acks", broadcast = false)
    fun send(@Payload s: MessageSendDto): SendAck {
        Authz.require("chat:message:send")
        val conversation = s.conversationId ?: throw DomainException("conversation-required", "Name the conversation")
        val m = chat.send(conversation, s)
        return SendAck(s.clientMsgId, conversation, m.id, m.seq)
    }

    @MessageMapping("chat.read")
    fun read(@Payload r: ReadDto) {
        chat.read(r.conversationId ?: throw DomainException("conversation-required", "Name the conversation"), r.lastReadSeq)
    }

    @MessageMapping("chat.typing")
    fun typing(@Payload t: TypingDto) {
        Authz.require("chat:message:send")
        chat.typing(t.conversationId)
    }

    /** Problems go back to the sender only, with the clientMsgId so the app can mark that message as failed. */
    @MessageExceptionHandler
    @SendToUser("/queue/errors", broadcast = false)
    fun error(e: Exception, message: Message<*>): SendAck {
        val body = (message.payload as? ByteArray)?.let { runCatching { json.readTree(it) }.getOrNull() }
        val clientMsgId = body?.get("clientMsgId")?.asString().orEmpty()
        val conversation = body?.get("conversationId")?.asString()?.let { runCatching { UUID.fromString(it) }.getOrNull() } ?: UUID(0, 0)
        val code = when (e) {
            is DomainException -> e.code
            is AccessDeniedProblem -> "forbidden"
            else -> "internal-error".also { log.error("Chat frame failed", e) }
        }
        return SendAck(clientMsgId, conversation, code = code, message = e.message)
    }
}
