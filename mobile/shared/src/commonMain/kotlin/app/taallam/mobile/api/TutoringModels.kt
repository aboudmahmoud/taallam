package app.taallam.mobile.api

import kotlinx.serialization.Serializable

@Serializable
data class CancellationPolicy(val fullRefundHoursBefore: Int = 24, val partialRefundHoursBefore: Int = 6, val partialRefundPct: Double = 50.0)

@Serializable
data class TutoringSession(val id: String, val startsAt: String, val endsAt: String, val seatsLeft: Int = 0, val waitlistCount: Int = 0)

@Serializable
data class TutoringOffering(
    val id: String,
    val title: LocalizedText,
    val description: LocalizedText? = null,
    val teacherName: String? = null,
    val pricing: String,
    val price: Money,
    val cancellationPolicy: CancellationPolicy? = null,
    val upcomingSessions: List<TutoringSession> = emptyList(),
)

@Serializable
data class Booking(
    val id: String,
    val sessionId: String,
    val status: String,
    val learnerName: String? = null,
    val holdExpiresAt: String? = null,
    val waitlistPosition: Int? = null,
    val invoiceId: String? = null,
    val checkInQr: String? = null,
    val refund: Money? = null,
    val price: Money? = null,
    val paid: Boolean = false,
    val cancelReason: String? = null,
    val offeringTitle: LocalizedText,
    val sessionStartsAt: String,
    val onlineUrl: String? = null,
    val packageSessions: Int = 1,
)

@Serializable
data class BookSeat(val sessionId: String, val learnerId: String? = null, val payAt: String)

@Serializable
data class LearnerProfile(val id: String, val fullName: String, val minor: Boolean, val guardianConsent: String, val guardianPhone: String? = null)

@Serializable
data class ConsentCode(val code: String)
