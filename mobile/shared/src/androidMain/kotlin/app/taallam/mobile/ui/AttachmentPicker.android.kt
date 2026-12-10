package app.taallam.mobile.ui

import android.graphics.Bitmap
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.platform.LocalContext
import app.taallam.mobile.feature.homework.PickedFile
import java.io.ByteArrayOutputStream

/** Camera preview capture (no storage permission needed) and the system document picker for images and PDFs. */
@Composable
actual fun rememberAttachmentPicker(onPicked: (PickedFile) -> Unit): AttachmentPicker {
    val context = LocalContext.current
    val camera = rememberLauncherForActivityResult(ActivityResultContracts.TakePicturePreview()) { bitmap: Bitmap? ->
        if (bitmap != null) {
            val out = ByteArrayOutputStream()
            bitmap.compress(Bitmap.CompressFormat.JPEG, 85, out)
            onPicked(PickedFile("photo-${System.currentTimeMillis()}.jpg", "image/jpeg", out.toByteArray()))
        }
    }
    val chooser = rememberLauncherForActivityResult(ActivityResultContracts.GetContent()) { uri ->
        if (uri != null) {
            val resolver = context.contentResolver
            val mime = resolver.getType(uri) ?: "application/octet-stream"
            val bytes = resolver.openInputStream(uri)?.use { it.readBytes() }
            if (bytes != null) onPicked(PickedFile(uri.lastPathSegment?.substringAfterLast('/') ?: "file", mime, bytes))
        }
    }
    return remember(camera, chooser) {
        object : AttachmentPicker {
            override val canCapture = true
            override val canPick = true
            override fun capture() = camera.launch(null)
            override fun pick() = chooser.launch("*/*")
        }
    }
}
