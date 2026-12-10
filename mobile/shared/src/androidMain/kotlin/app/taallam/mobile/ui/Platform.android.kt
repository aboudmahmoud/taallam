package app.taallam.mobile.ui

import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.platform.LocalContext

@Composable
actual fun OnBack(enabled: Boolean, action: () -> Unit) = BackHandler(enabled, action)

/** The system's own "save to" screen: no storage permission is needed. */
@Composable
actual fun rememberPdfSaver(): ((fileName: String, pdf: ByteArray) -> Unit)? {
    val context = LocalContext.current
    val waiting = remember { arrayOfNulls<ByteArray>(1) }
    val launcher = rememberLauncherForActivityResult(ActivityResultContracts.CreateDocument("application/pdf")) { uri ->
        val pdf = waiting[0]
        waiting[0] = null
        if (uri != null && pdf != null) context.contentResolver.openOutputStream(uri)?.use { it.write(pdf) }
    }
    return remember(launcher) {
        { name, pdf ->
            waiting[0] = pdf
            launcher.launch(name)
        }
    }
}
