package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.api.BusPosition

/** The host JVM target runs tests only; it has no location. */
@Composable
actual fun rememberBusLocation(tracking: Boolean, onPosition: (BusPosition) -> Unit): BusLocation = NoBusLocation
