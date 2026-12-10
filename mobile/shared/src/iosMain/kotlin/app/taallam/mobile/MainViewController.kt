package app.taallam.mobile

import androidx.compose.ui.window.ComposeUIViewController
import app.taallam.mobile.auth.KeychainVault
import app.taallam.mobile.feature.login.AppKind
import app.taallam.mobile.offline.UserDefaultsLocalStore
import app.taallam.mobile.ui.App
import app.taallam.mobile.ui.Brand
import platform.UIKit.UIDevice

/**
 * Entry point used by the iOS app's SwiftUI host. A branded build passes its institution's code and colour; the apps for
 * students and parents pass "STUDENT" or "PARENT" as [audience].
 */
fun MainViewController(baseUrl: String, tenantCode: String? = null, primaryColor: String? = null, audience: String = "ALL") = ComposeUIViewController {
    App(baseUrl = baseUrl, deviceName = "Ta'allam iOS (${UIDevice.currentDevice.model})", localStore = UserDefaultsLocalStore(), brand = tenantCode?.let { Brand(it, primaryColor) }, kind = AppKind.valueOf(audience), vault = KeychainVault())
}
