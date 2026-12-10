package app.taallam.mobile.ui

import androidx.compose.runtime.Composable

/** The system's back gesture or button, where there is one (Android); screens there go back instead of closing the app. */
@Composable
expect fun OnBack(enabled: Boolean = true, action: () -> Unit)

/** Keeps a PDF where the person chooses. Null on a platform that has nowhere to keep it. */
@Composable
expect fun rememberPdfSaver(): ((fileName: String, pdf: ByteArray) -> Unit)?
