@file:OptIn(ExperimentalForeignApi::class, BetaInteropApi::class)

package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.uikit.LocalUIViewController
import kotlinx.cinterop.BetaInteropApi
import kotlinx.cinterop.ExperimentalForeignApi
import kotlinx.cinterop.addressOf
import kotlinx.cinterop.usePinned
import platform.Foundation.NSData
import platform.Foundation.NSTemporaryDirectory
import platform.Foundation.NSURL
import platform.Foundation.create
import platform.Foundation.writeToURL
import platform.UIKit.UIActivityViewController
import platform.UIKit.popoverPresentationController

/** iOS has no back button; every screen has its own. */
@Composable
actual fun OnBack(enabled: Boolean, action: () -> Unit) = Unit

/** The share sheet, whose "Save to Files" keeps the PDF. */
@Composable
actual fun rememberPdfSaver(): ((fileName: String, pdf: ByteArray) -> Unit)? {
    val controller = LocalUIViewController.current
    return remember(controller) {
        { name, pdf ->
            if (pdf.isNotEmpty()) {
                val data = pdf.usePinned { NSData.create(bytes = it.addressOf(0), length = pdf.size.toULong()) }
                val file = NSURL.fileURLWithPath(NSTemporaryDirectory() + name)
                if (data.writeToURL(file, true)) {
                    val sheet = UIActivityViewController(listOf(file), null)
                    sheet.popoverPresentationController?.sourceView = controller.view
                    controller.presentViewController(sheet, true, null)
                }
            }
        }
    }
}
