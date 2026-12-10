package app.taallam.mobile.api

import app.taallam.mobile.auth.TokenStore
import io.ktor.client.HttpClient
import io.ktor.client.call.body
import io.ktor.client.plugins.contentnegotiation.ContentNegotiation
import io.ktor.client.plugins.defaultRequest
import io.ktor.client.request.HttpRequestBuilder
import io.ktor.client.request.bearerAuth
import io.ktor.client.request.get
import io.ktor.client.request.header
import io.ktor.client.request.parameter
import io.ktor.client.request.post
import io.ktor.client.request.put
import io.ktor.client.request.setBody
import io.ktor.client.request.delete
import io.ktor.client.request.patch
import io.ktor.client.statement.HttpResponse
import io.ktor.http.ContentType
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.contentType
import io.ktor.http.encodeURLPathPart
import io.ktor.http.isSuccess
import io.ktor.serialization.kotlinx.json.json
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject

/** Typed client for the endpoints the mobile shell uses. Adds bearer token and language; refreshes once on 401. */
class TaallamApi(
    baseUrl: String,
    private val tokens: TokenStore,
    private val language: () -> String,
    client: HttpClient = HttpClient(),
) {
    private val http = client.config {
        install(ContentNegotiation) { json(Json { ignoreUnknownKeys = true; explicitNulls = false }) }
        defaultRequest { url(baseUrl) }
        expectSuccess = false
    }

    suspend fun branding(tenantCode: String): Branding =
        read(http.get("api/v1/public/tenants/${tenantCode.encodeURLPathPart()}/branding") { lang() })

    suspend fun requestOtp(tenantCode: String, phone: String): OtpChallenge =
        read(http.post("api/v1/auth/otp/request") { lang(); json(OtpRequest(tenantCode, phone, locale = language())) })

    suspend fun signInMode(): SignInMode = read(http.get("api/v1/public/sign-in-mode") { lang() })

    /** Sends a code to a phone before the institution is known. */
    suspend fun requestPhoneCode(phone: String): OtpChallenge = read(http.post("api/v1/auth/phone/request") { lang(); json(PhoneCodeRequest(phone, language())) })

    /** The accounts of the phone just proven, in every institution, that [audience]'s app may open. */
    suspend fun phoneAccounts(challengeId: String, code: String, audience: String): List<QuickAccount> =
        read<PhoneAccounts>(http.post("api/v1/auth/phone/accounts") { lang(); json(PhoneAccountsRequest(challengeId, code, audience)) }).accounts

    suspend fun token(request: TokenRequest): TokenResponse = read(http.post("api/v1/auth/token") { lang(); json(request) })

    suspend fun me(): Me = authed { http.get("api/v1/auth/me") { it() } }

    suspend fun sessions(): List<UserSession> = authed { http.get("api/v1/auth/sessions") { it() } }

    suspend fun revokeSession(id: String) {
        authed<Unit> { http.delete("api/v1/auth/sessions/$id") { it() } }
    }

    /** Students the caller may see: a parent gets their children, a student themself, a teacher their classes. */
    suspend fun students(query: String? = null, limit: Int = 100): StudentPage = authed {
        http.get("api/v1/students") { it(); parameter("limit", limit); query?.takeIf { q -> q.isNotBlank() }?.let { q -> parameter("q", q) } }
    }

    suspend fun student(id: String): StudentDetail = authed { http.get("api/v1/students/${id.encodeURLPathPart()}") { it() } }

    /** The signed digital ID card as a PNG (its QR is verified by the school's scanners). */
    suspend fun idCardImage(id: String): ByteArray = authed {
        http.get("api/v1/students/${id.encodeURLPathPart()}/id-card") { it(); parameter("format", "PNG") }
    }

    /** The caller's current teaching assignments (teachers see only their own). */
    suspend fun myAssignments(): List<TeachingAssignment> = authed { http.get("api/v1/teaching-assignments") { it() } }

    suspend fun roster(assignmentId: String): List<StudentSummary> =
        authed { http.get("api/v1/teaching-assignments/${assignmentId.encodeURLPathPart()}/roster") { it() } }

    /** Lessons of the caller's timetable changed since [since] (null: everything). */
    suspend fun syncTimetable(since: String?, limit: Int = 500): SyncPage<SyncLesson> = authed {
        http.get("api/v1/sync/timetable") { it(); parameter("limit", limit); since?.let { s -> parameter("since", s) } }
    }

    /** The teacher's class rosters; an empty page when nothing changed since the [since] snapshot. */
    suspend fun syncRosters(since: String?): SyncPage<Roster> = authed {
        http.get("api/v1/sync/rosters") { it(); since?.let { s -> parameter("since", s) } }
    }

    /** Replays offline writes (at most 100); each gets its own outcome. */
    suspend fun pushOps(ops: List<SyncOp>): List<SyncOpResult> = authed { http.post("api/v1/sync/ops") { it(); json(ops) } }

    suspend fun notifications(unreadOnly: Boolean = false): NotificationPage = authed {
        http.get("api/v1/notifications") { it(); if (unreadOnly) parameter("unreadOnly", true) }
    }

    suspend fun markRead(request: MarkRead) {
        authed<Unit> { http.post("api/v1/notifications/read") { it(); json(request) } }
    }

    suspend fun ledger(studentId: String): StudentLedger =
        authed { http.get("api/v1/students/${studentId.encodeURLPathPart()}/ledger") { it() } }

    suspend fun invoices(studentId: String): InvoicePage = authed {
        http.get("api/v1/invoices") { it(); parameter("studentId", studentId); parameter("limit", 200) }
    }

    suspend fun paymentGateways(): List<PaymentGatewayInfo> = authed { http.get("api/v1/payment-gateways") { it() } }

    /** Starts a gateway checkout. The same [idempotencyKey] on a retry returns the same session instead of a second payment. */
    suspend fun payOnline(request: OnlinePaymentRequest, idempotencyKey: String): OnlinePaymentSession = authed {
        http.post("api/v1/payments/online") { it(); header("Idempotency-Key", idempotencyKey); json(request) }
    }

    /** The caller's teaching plans (a teacher sees their classes'). */
    suspend fun teachingPlans(): List<TeachingPlan> = authed { http.get("api/v1/teaching-plans") { it() } }

    suspend fun syllabus(id: String): Syllabus = authed { http.get("api/v1/syllabi/${id.encodeURLPathPart()}") { it() } }

    suspend fun deliveries(planId: String): List<LessonDelivery> =
        authed { http.get("api/v1/teaching-plans/${planId.encodeURLPathPart()}/deliveries") { it() } }

    suspend fun coverage(classId: String, subjectId: String): List<CoverageRow> = authed {
        http.get("api/v1/coverage") { it(); parameter("classId", classId); parameter("subjectId", subjectId) }
    }

    /** Everything on one student's calendar between two days (at most 62 apart). */
    suspend fun studentCalendar(studentId: String, from: String, to: String): List<Occurrence> = authed {
        http.get("api/v1/calendar/view") { it(); parameter("ownerType", "STUDENT"); parameter("ownerId", studentId); parameter("from", from); parameter("to", to) }
    }

    suspend fun attendanceSummary(studentId: String, from: String, to: String): AttendanceSummary? = authed<List<AttendanceSummary>> {
        http.get("api/v1/attendance/summary") { it(); parameter("studentId", studentId); parameter("from", from); parameter("to", to) }
    }.firstOrNull()

    /** Published lessons for a student or parent; a teacher's own and shared items. */
    suspend fun content(query: String? = null, limit: Int = 100): ContentPage = authed {
        http.get("api/v1/content") { it(); parameter("limit", limit); query?.takeIf { q -> q.isNotBlank() }?.let { q -> parameter("q", q) } }
    }

    suspend fun contentItem(id: String): ContentItem = authed { http.get("api/v1/content/${id.encodeURLPathPart()}") { it() } }

    /** The published version with short-lived signed links to its files (R6.3). */
    suspend fun offlinePackage(id: String): OfflinePackage =
        authed { http.get("api/v1/content/${id.encodeURLPathPart()}/offline-package") { it() } }

    /** Downloads a signed link (the signature authorizes it; no token is sent with it). */
    suspend fun download(url: String): ByteArray = read(http.get(url))

    suspend fun homework(status: String? = null, studentId: String? = null): HomeworkPage = authed {
        http.get("api/v1/homework") { it(); parameter("limit", 100); studentId?.let { s -> parameter("studentId", s) }; status?.let { s -> parameter("status", s) } }
    }

    suspend fun homeworkItem(id: String): Homework = authed { http.get("api/v1/homework/${id.encodeURLPathPart()}") { it() } }

    suspend fun submissions(homeworkId: String): List<Submission> =
        authed { http.get("api/v1/homework/${homeworkId.encodeURLPathPart()}/submissions") { it() } }

    /** Hands in homework. The same [idempotencyKey] on a retry returns the first submission instead of a second one. */
    suspend fun submitHomework(homeworkId: String, body: SubmissionWrite, idempotencyKey: String): Submission = authed {
        http.post("api/v1/homework/${homeworkId.encodeURLPathPart()}/submissions") { it(); header("Idempotency-Key", idempotencyKey); json(body) }
    }

    // ── online exams (M14) ──

    suspend fun myExams(): List<ExamSitting> = authed { http.get("api/v1/me/exams") { it() } }

    /** The online exams of a guardian's child (or of the caller): when, and whether they were handed in. */
    suspend fun studentExams(studentId: String): List<ExamSitting> = authed { http.get("api/v1/students/${studentId.encodeURLPathPart()}/exams") { it() } }

    /** A published exam's paper with the student's marks, as a PDF. */
    suspend fun examPaper(assessmentId: String, studentId: String): ByteArray = authed {
        http.get("api/v1/results/exams/${assessmentId.encodeURLPathPart()}/students/${studentId.encodeURLPathPart()}/paper") { it(); parameter("lang", language()) }
    }

    /** Starts (or rejoins) the attempt on this device; the server refuses a second device while the first is active. */
    suspend fun startAttempt(sittingId: String, body: StartAttempt): AttemptPaper =
        authed { http.post("api/v1/sittings/${sittingId.encodeURLPathPart()}/attempts") { it(); json(body) } }

    suspend fun attempt(id: String): AttemptPaper = authed { http.get("api/v1/attempts/${id.encodeURLPathPart()}") { it() } }

    /** Sends journal entries; the server keeps the newest per question by sequence number and returns what it holds. */
    suspend fun saveAnswers(attemptId: String, items: List<AnswerSave>, deviceId: String): SaveResult = authed {
        http.post("api/v1/attempts/${attemptId.encodeURLPathPart()}/answers") { it(); header("X-Device-Id", deviceId); json(items) }
    }

    suspend fun logEvents(attemptId: String, events: List<IntegrityEvent>, deviceId: String) {
        authed<Unit> { http.post("api/v1/attempts/${attemptId.encodeURLPathPart()}/events") { it(); header("X-Device-Id", deviceId); json(events) } }
    }

    /** Submits with the entries still unacknowledged (idempotent). */
    suspend fun submitAttempt(attemptId: String, items: List<AnswerSave>, deviceId: String): AttemptStatusRow = authed {
        http.post("api/v1/attempts/${attemptId.encodeURLPathPart()}/submit") { it(); header("X-Device-Id", deviceId); json(items) }
    }

    // ── results and appeals (M16, M18) ──

    suspend fun results(studentId: String? = null): List<ComputedResult> = authed {
        http.get("api/v1/results") { it(); studentId?.let { s -> parameter("studentId", s) } }
    }

    suspend fun subjects(): List<SubjectRef> = authed { http.get("api/v1/subjects") { it() } }

    suspend fun appeals(): AppealPage = authed { http.get("api/v1/appeals") { it(); parameter("limit", 200) } }

    suspend fun fileAppeal(body: FileAppeal): Appeal = authed { http.post("api/v1/appeals") { it(); json(body) } }

    suspend fun transitionAppeal(id: String, action: String): Appeal =
        authed { http.post("api/v1/appeals/${id.encodeURLPathPart()}/transition") { it(); json(AppealTransition(action)) } }

    /** Upload ticket flow: ask for a ticket, then PUT the bytes to it. Returns the stored file id. */
    suspend fun upload(fileName: String, mime: String, bytes: ByteArray, purpose: String): String {
        val ticket: FileTicket = authed { http.post("api/v1/files") { it(); json(FileTicketRequest(fileName, mime, bytes.size.toLong(), purpose)) } }
        authed<Unit> { http.put(ticket.uploadUrl) { it(); contentType(ContentType.parse(mime)); setBody(bytes) } }
        return ticket.fileId
    }

    // ── chat (M23) ──

    suspend fun conversations(): ConversationPage = authed { http.get("api/v1/conversations") { it(); parameter("limit", 200) } }

    suspend fun conversation(id: String): Conversation = authed { http.get("api/v1/conversations/${id.encodeURLPathPart()}") { it() } }

    /** The newest messages, or those after [afterSeq] (gap filling after a reconnect), oldest first. */
    suspend fun messages(conversationId: String, afterSeq: Long? = null, limit: Int = 100): List<ChatMessage> = authed {
        http.get("api/v1/conversations/${conversationId.encodeURLPathPart()}/messages") { it(); parameter("limit", limit); afterSeq?.let { s -> parameter("afterSeq", s) } }
    }

    /** Sends over REST; the same clientMsgId returns the message stored the first time. */
    suspend fun sendMessage(conversationId: String, send: MessageSend): ChatMessage =
        authed { http.post("api/v1/conversations/${conversationId.encodeURLPathPart()}/messages") { it(); json(send) } }

    suspend fun markConversationRead(conversationId: String, lastReadSeq: Long) {
        authed<Unit> { http.post("api/v1/conversations/${conversationId.encodeURLPathPart()}/read") { it(); json(ReadReceipt(lastReadSeq)) } }
    }

    suspend fun createConversation(body: ConversationCreate): Conversation = authed { http.post("api/v1/conversations") { it(); json(body) } }

    suspend fun chatContacts(q: String? = null): List<ChatContact> =
        authed { http.get("api/v1/chat/contacts") { it(); q?.takeIf { x -> x.isNotBlank() }?.let { x -> parameter("q", x) } } }

    suspend fun deleteMessage(id: String) {
        authed<Unit> { http.delete("api/v1/messages/${id.encodeURLPathPart()}") { it() } }
    }

    suspend fun reportMessage(id: String, reason: String) {
        authed<Unit> { http.post("api/v1/messages/${id.encodeURLPathPart()}/report") { it(); json(ReportBody(reason)) } }
    }

    /** File metadata with a short-lived download link (only for files the caller may read). */
    suspend fun fileInfo(id: String): FileInfo = authed { http.get("api/v1/files/${id.encodeURLPathPart()}") { it() } }

    /** A current access token for the live chat connection (refreshed when close to expiry). */
    suspend fun liveToken(): String? = try {
        tokens.accessToken(refreshCall)
    } catch (_: ApiException) {
        null
    } catch (_: kotlinx.io.IOException) {
        null
    }

    // ── tutoring (M26) ──

    suspend fun tutoringOfferings(): List<TutoringOffering> = authed { http.get("api/v1/tutoring/offerings") { it() } }

    /** The caller's own bookings (a guardian's: their children's). */
    suspend fun myBookings(): List<Booking> = authed { http.get("api/v1/tutoring/bookings") { it(); parameter("mine", true) } }

    /** Books a seat. The same [idempotencyKey] on a retry returns the first booking instead of a second one. */
    suspend fun bookSeat(body: BookSeat, idempotencyKey: String): Booking =
        authed { http.post("api/v1/tutoring/bookings") { it(); header("Idempotency-Key", idempotencyKey); json(body) } }

    suspend fun cancelBooking(id: String): Booking = authed { http.post("api/v1/tutoring/bookings/${id.encodeURLPathPart()}/cancel") { it() } }

    /** The booking's check-in code as a PNG, read by the scanner at the door. */
    suspend fun bookingCode(id: String): ByteArray = authed { http.get("api/v1/tutoring/bookings/${id.encodeURLPathPart()}/qr") { it() } }

    suspend fun learnerProfile(): LearnerProfile = authed { http.get("api/v1/tutoring/learners/me") { it() } }

    suspend fun confirmGuardianConsent(code: String): LearnerProfile =
        authed { http.post("api/v1/tutoring/learners/me/guardian-consent") { it(); json(ConsentCode(code)) } }

    suspend fun resendGuardianConsent(): LearnerProfile = authed { http.post("api/v1/tutoring/learners/me/guardian-consent/resend") { it() } }

    // ── nursery (M31) ──

    suspend fun dailyReport(studentId: String, day: String): DailyReport? =
        authed<List<DailyReport>> { http.get("api/v1/nursery/daily-reports") { it(); parameter("studentId", studentId); parameter("day", day) } }.firstOrNull()

    suspend fun pickupAuthorizations(studentId: String): List<PickupAuthorization> =
        authed { http.get("api/v1/nursery/pickup-authorizations") { it(); parameter("studentId", studentId) } }

    suspend fun authorizePickup(body: PickupAuthorization): PickupAuthorization = authed { http.post("api/v1/nursery/pickup-authorizations") { it(); json(body) } }

    suspend fun revokePickup(id: String) {
        authed<Unit> { http.delete("api/v1/nursery/pickup-authorizations/${id.encodeURLPathPart()}") { it() } }
    }

    /** Sends a one-time code to the authorized person; a guardian also sees it, to pass it on. */
    suspend fun pickupCode(authorizationId: String, studentId: String): PickupCode =
        authed { http.post("api/v1/nursery/pickup-authorizations/${authorizationId.encodeURLPathPart()}/code") { it(); json(PickupCodeRequest(studentId)) } }

    // ── add-ons (M34) ──

    /** A family sees the routes of its own children, with only their stops; staff also see whether they run the route. */
    suspend fun busRoutes(): List<BusRoute> = authed { http.get("api/v1/addons/transport/routes") { it() } }

    suspend fun liveBus(tripId: String): LiveBus = authed { http.get("api/v1/addons/transport/trips/${tripId.encodeURLPathPart()}/positions") { it() } }

    suspend fun startTrip(routeId: String, direction: String): BusTrip =
        authed { http.post("api/v1/addons/transport/routes/${routeId.encodeURLPathPart()}/trips") { it(); json(BusTripStart(direction)) } }

    /** Sends positions; one sent twice is stored once. */
    suspend fun postPositions(tripId: String, positions: List<BusPosition>) {
        authed<Unit> { http.post("api/v1/addons/transport/trips/${tripId.encodeURLPathPart()}/positions") { it(); json(positions) } }
    }

    suspend fun endTrip(tripId: String) {
        authed<Unit> { http.post("api/v1/addons/transport/trips/${tripId.encodeURLPathPart()}/end") { it() } }
    }

    suspend fun canteenProducts(): List<CanteenProduct> = authed { http.get("api/v1/addons/canteen/products") { it() } }

    suspend fun canteenWallet(studentId: String): CanteenWallet = authed { http.get("api/v1/addons/canteen/wallets/${studentId.encodeURLPathPart()}") { it() } }

    /** Merge-patch: only the given members change; a null dailyLimit removes the limit. */
    suspend fun configureWallet(studentId: String, patch: JsonObject): CanteenWallet = authed {
        http.patch("api/v1/addons/canteen/wallets/${studentId.encodeURLPathPart()}") { it(); json(patch) }
    }

    /** Issues the invoice of a top-up; the wallet is credited once it is paid. */
    suspend fun topUpWallet(studentId: String, amount: Money): TopUp =
        authed { http.post("api/v1/addons/canteen/wallets/${studentId.encodeURLPathPart()}/top-ups") { it(); json(TopUpRequest(amount)) } }

    // ── university (M32) ──

    /** The terms of the running academic year of the student's branch. */
    suspend fun currentTerms(): List<TermRef> {
        val branch = authed<List<BranchRef>> { http.get("api/v1/branches") { it() } }.firstOrNull() ?: return emptyList()
        val years: List<AcademicYearRef> = authed { http.get("api/v1/academic-years") { it(); parameter("branchId", branch.id) } }
        val year = years.firstOrNull { it.status == "ACTIVE" } ?: return emptyList()
        return authed { http.get("api/v1/academic-years/${year.id.encodeURLPathPart()}/terms") { it() } }
    }

    suspend fun courses(): List<Course> = authed { http.get("api/v1/university/courses") { it() } }

    suspend fun sections(termId: String): List<CourseSection> = authed { http.get("api/v1/university/sections") { it(); parameter("termId", termId) } }

    /** Null until the office sets the registration dates of the term. */
    suspend fun registrationWindow(termId: String): RegistrationWindow? = try {
        authed { http.get("api/v1/university/registration-windows/${termId.encodeURLPathPart()}") { it() } }
    } catch (e: ApiException) {
        if (e.status == 404) null else throw e
    }

    suspend fun registrations(termId: String): List<CourseRegistration> = authed { http.get("api/v1/university/registrations") { it(); parameter("termId", termId) } }

    suspend fun register(sectionId: String, idempotencyKey: String): CourseRegistration =
        authed { http.post("api/v1/university/registrations") { it(); header("Idempotency-Key", idempotencyKey); json(RegisterSection(sectionId)) } }

    suspend fun dropCourse(id: String): CourseRegistration = authed { http.post("api/v1/university/registrations/${id.encodeURLPathPart()}/drop") { it() } }

    suspend fun standing(studentId: String): AcademicStanding = authed { http.get("api/v1/university/students/${studentId.encodeURLPathPart()}/standing") { it() } }

    // ── tickets (M10) ──

    /** A dashboard (R30) over a date range; [scopeId] picks the child, class or branch it is about. */
    suspend fun dashboard(kind: String, scopeId: String?, from: String?, to: String?): Dashboard = authed {
        http.get("api/v1/dashboards/${kind.encodeURLPathPart()}") {
            it()
            parameter("periodKind", "RANGE")
            scopeId?.let { v -> parameter("scopeId", v) }
            from?.let { v -> parameter("from", v) }
            to?.let { v -> parameter("to", v) }
        }
    }

    suspend fun tickets(): TicketPage = authed { http.get("api/v1/tickets") { it(); parameter("limit", 200) } }

    suspend fun ticket(id: String): Ticket = authed { http.get("api/v1/tickets/${id.encodeURLPathPart()}") { it() } }

    suspend fun createTicket(body: TicketWrite): Ticket = authed { http.post("api/v1/tickets") { it(); json(body) } }

    /** Merge-patch guarded by the version the caller saw. */
    suspend fun updateTicket(id: String, version: Long, body: TicketWrite): Ticket =
        authed { http.patch("api/v1/tickets/${id.encodeURLPathPart()}") { it(); header(HttpHeaders.IfMatch, "\"$version\""); json(body) } }

    suspend fun commentTicket(id: String, body: CommentWrite) {
        authed<Unit> { http.post("api/v1/tickets/${id.encodeURLPathPart()}/comments") { it(); json(body) } }
    }

    suspend fun logout() {
        runCatching { authed<Unit> { http.post("api/v1/auth/logout") { it() } } }
        tokens.clear()
    }

    private val refreshCall: suspend (String, String) -> TokenResponse? = { tenant, rt ->
        // Only the server's refusal ends the session: without a connection the person stays signed in and sees the saved copies.
        try {
            token(TokenRequest("refresh_token", tenant, refreshToken = rt))
        } catch (e: ApiException) {
            if (e.status in 400..499 && e.status != 429) null else throw e
        }
    }

    private suspend inline fun <reified T> authed(send: (HttpRequestBuilder.() -> Unit) -> HttpResponse): T {
        val token = tokens.accessToken(refreshCall) ?: throw ApiException(401, "unauthenticated")
        val first = send { lang(); bearerAuth(token) }
        if (first.status != HttpStatusCode.Unauthorized) return read(first)
        if (!tokens.refresh(refreshCall, token)) throw ApiException(401, "unauthenticated")
        val again = tokens.accessToken(refreshCall) ?: throw ApiException(401, "unauthenticated")
        return read(send { lang(); bearerAuth(again) })
    }

    private fun HttpRequestBuilder.lang() = header(HttpHeaders.AcceptLanguage, language())

    private inline fun <reified B> HttpRequestBuilder.json(body: B) {
        contentType(ContentType.Application.Json)
        setBody(body)
    }

    private suspend inline fun <reified T> read(response: HttpResponse): T {
        if (!response.status.isSuccess()) {
            val problem = runCatching { response.body<Problem>() }.getOrNull()
            val code = problem?.code ?: if (response.status == HttpStatusCode.NotFound) "not-found" else "unknown"
            throw ApiException(response.status.value, code)
        }
        @Suppress("UNCHECKED_CAST")
        return if (T::class == Unit::class) Unit as T else response.body()
    }
}
