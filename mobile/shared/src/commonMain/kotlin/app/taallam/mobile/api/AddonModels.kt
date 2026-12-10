package app.taallam.mobile.api

import kotlinx.serialization.Serializable

// Add-ons (M34): school bus and canteen, shapes as in api/openapi/taallam.yaml.

@Serializable
data class BusStop(val id: String, val name: String, val lat: Double, val lng: Double)

@Serializable
data class BusRoute(
    val id: String,
    val name: LocalizedText,
    val vehiclePlate: String? = null,
    val stops: List<BusStop> = emptyList(),
    val activeTripId: String? = null,
    /** The caller is this route's driver or supervisor. */
    val canDrive: Boolean = false,
)

@Serializable
data class BusTripStart(val direction: String)

@Serializable
data class BusTrip(val id: String)

@Serializable
data class BusPosition(val lat: Double, val lng: Double, val speedKmh: Double? = null, val heading: Double? = null, val at: String)

@Serializable
data class BusEta(val stopId: String, val eta: String)

@Serializable
data class LiveBus(val position: BusPosition? = null, val etas: List<BusEta> = emptyList())

@Serializable
data class CanteenProduct(val id: String, val name: LocalizedText, val price: Money)

@Serializable
data class WalletEntry(val at: String, val kind: String, val total: Money, val items: List<String> = emptyList())

@Serializable
data class CanteenWallet(
    val studentId: String,
    val balance: Money,
    /** Null: no limit. */
    val dailyLimit: Money? = null,
    val spentToday: Money? = null,
    val allergies: List<String> = emptyList(),
    val blockedProductIds: List<String> = emptyList(),
    val recent: List<WalletEntry> = emptyList(),
    /** The invoice of a top-up that waits for payment. */
    val pendingInvoiceId: String? = null,
)

@Serializable
data class TopUpRequest(val amount: Money)

@Serializable
data class TopUp(val id: String, val invoiceId: String? = null, val status: String)
