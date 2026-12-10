package app.taallam.mobile

import androidx.compose.ui.window.ComposeUIViewController
import app.taallam.mobile.offline.UserDefaultsLocalStore
import app.taallam.mobile.ui.App
import app.taallam.mobile.ui.Brand
import platform.UIKit.UIDevice

/** Entry point used by the iOS app's SwiftUI host. A branded build passes its institution's code and colour. */
fun MainViewController(baseUrl: String, tenantCode: String? = null, primaryColor: String? = null) = ComposeUIViewController {
    App(baseUrl = baseUrl, deviceName = "Ta'allam iOS (${UIDevice.currentDevice.model})", localStore = UserDefaultsLocalStore(), brand = tenantCode?.let { Brand(it, primaryColor) })
}
