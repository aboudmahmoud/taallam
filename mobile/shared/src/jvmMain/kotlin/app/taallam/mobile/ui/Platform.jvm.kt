package app.taallam.mobile.ui

import androidx.compose.runtime.Composable

/** The host JVM target runs tests only. */
@Composable
actual fun OnBack(enabled: Boolean, action: () -> Unit) = Unit

@Composable
actual fun rememberPdfSaver(): ((fileName: String, pdf: ByteArray) -> Unit)? = null
