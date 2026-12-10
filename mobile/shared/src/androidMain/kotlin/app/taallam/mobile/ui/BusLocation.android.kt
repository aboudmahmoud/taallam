package app.taallam.mobile.ui

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Bundle
import android.os.Looper
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalView
import app.taallam.mobile.api.BusPosition
import java.time.Instant

private const val EVERY_MS = 15_000L

/** The phone's own location service, only while the trip screen is open; asks for the permission when the trip starts. */
@Composable
actual fun rememberBusLocation(tracking: Boolean, onPosition: (BusPosition) -> Unit): BusLocation {
    val context = LocalContext.current
    val view = LocalView.current
    val report by rememberUpdatedState(onPosition)
    var granted by remember { mutableStateOf(allowed(context)) }
    var refused by remember { mutableStateOf(false) }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) {
        granted = allowed(context)
        refused = !granted
    }
    val ask = { permission.launch(arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)) }
    DisposableEffect(tracking, granted) {
        val stop = if (tracking && granted) listen(context) { report(it) } else null
        if (tracking && !granted && !refused) ask()
        if (stop != null) view.keepScreenOn = true
        onDispose {
            if (stop != null) {
                stop()
                view.keepScreenOn = false
            }
        }
    }
    val hasLocation = remember { context.packageManager.hasSystemFeature(PackageManager.FEATURE_LOCATION) }
    return object : BusLocation {
        override val available = hasLocation
        override val refused = refused
        override fun askAgain() = ask()
    }
}

private fun holds(context: Context, permission: String) = context.checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED

private fun allowed(context: Context) = holds(context, Manifest.permission.ACCESS_FINE_LOCATION) || holds(context, Manifest.permission.ACCESS_COARSE_LOCATION)

@SuppressLint("MissingPermission") // called only once [allowed] is true
private fun listen(context: Context, report: (BusPosition) -> Unit): () -> Unit {
    val manager = context.getSystemService(Context.LOCATION_SERVICE) as LocationManager
    val listener = object : LocationListener {
        private var lastAt = 0L
        private var lastGps = false

        override fun onLocationChanged(location: Location) {
            // Both providers answer: one position per interval, and a network guess never follows a fresh GPS fix.
            val gps = location.provider == LocationManager.GPS_PROVIDER
            val since = location.time - lastAt
            if (since < EVERY_MS / 2 || (!gps && lastGps && since < EVERY_MS * 2)) return
            lastAt = location.time
            lastGps = gps
            report(
                BusPosition(
                    lat = location.latitude, lng = location.longitude,
                    speedKmh = if (location.hasSpeed()) location.speed * 3.6 else null,
                    heading = if (location.hasBearing()) location.bearing.toDouble() else null,
                    at = Instant.ofEpochMilli(location.time).toString(),
                ),
            )
        }

        // These three have no default body before Android 11 (API 30).
        override fun onProviderEnabled(provider: String) = Unit
        override fun onProviderDisabled(provider: String) = Unit

        @Deprecated("Still abstract on Android 8 to 10")
        override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) = Unit
    }
    // With only the approximate permission the system refuses a GPS request.
    val wanted = listOfNotNull(LocationManager.GPS_PROVIDER.takeIf { holds(context, Manifest.permission.ACCESS_FINE_LOCATION) }, LocationManager.NETWORK_PROVIDER)
    wanted.filter { it in manager.allProviders }.forEach { manager.requestLocationUpdates(it, EVERY_MS, 0f, listener, Looper.getMainLooper()) }
    return { manager.removeUpdates(listener) }
}
