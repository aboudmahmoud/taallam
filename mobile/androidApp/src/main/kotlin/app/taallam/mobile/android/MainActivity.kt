package app.taallam.mobile.android

import android.os.Build
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import app.taallam.mobile.auth.KeystoreVault
import app.taallam.mobile.feature.login.AppKind
import app.taallam.mobile.offline.FileLocalStore
import app.taallam.mobile.ui.App
import app.taallam.mobile.ui.Brand
import java.io.File

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        val baseUrl = getString(R.string.api_base_url)
        // App-private storage: sandboxed and encrypted at rest by the platform (file-based encryption).
        val offline = FileLocalStore(File(filesDir, "offline"))
        val brand = BuildConfig.TENANT_CODE?.let { Brand(it, BuildConfig.PRIMARY_COLOR) }
        val kind = AppKind.valueOf(BuildConfig.AUDIENCE)
        val vault = KeystoreVault(applicationContext)
        setContent { App(baseUrl = baseUrl, deviceName = "Ta'allam Android (${Build.MODEL})", localStore = offline, brand = brand, kind = kind, vault = vault) }
    }
}
