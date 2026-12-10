package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.api.BusPosition

/** An iPhone can follow the bus but not report it yet (see docs/PROGRESS.md). */
@Composable
actual fun rememberBusLocation(tracking: Boolean, onPosition: (BusPosition) -> Unit): BusLocation = NoBusLocation
