package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.api.BusPosition

/** Reports where the device is, only for whoever runs a bus and only during the trip. */
interface BusLocation {
    val available: Boolean
    /** The person has refused the location permission. */
    val refused: Boolean
    fun askAgain()
}

/** While [tracking], the screen stays on and [onPosition] gets a position about every 15 seconds. */
@Composable
expect fun rememberBusLocation(tracking: Boolean, onPosition: (BusPosition) -> Unit): BusLocation

internal object NoBusLocation : BusLocation {
    override val available = false
    override val refused = false
    override fun askAgain() = Unit
}
