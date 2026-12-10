package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.feature.homework.PickedFile

/**
 * iOS has no picker wired yet (PHPickerViewController / UIImagePickerController need a UIKit host); students on iOS
 * can still hand in text. Tracked in docs/PROGRESS.md.
 */
@Composable
actual fun rememberAttachmentPicker(onPicked: (PickedFile) -> Unit): AttachmentPicker = NoAttachmentPicker
