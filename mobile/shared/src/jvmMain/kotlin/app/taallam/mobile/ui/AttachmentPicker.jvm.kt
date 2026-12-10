package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.feature.homework.PickedFile

/** The host JVM target runs tests only; it has no camera or file chooser. */
@Composable
actual fun rememberAttachmentPicker(onPicked: (PickedFile) -> Unit): AttachmentPicker = NoAttachmentPicker
