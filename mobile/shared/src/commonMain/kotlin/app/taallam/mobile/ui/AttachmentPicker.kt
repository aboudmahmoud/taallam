package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.feature.homework.PickedFile

/** Taking a photo of written work, or choosing an image/PDF, for a homework submission. */
interface AttachmentPicker {
    val canCapture: Boolean
    val canPick: Boolean
    fun capture()
    fun pick()
}

/** Platform picker; where a platform has none wired, both abilities are false and the buttons are hidden. */
@Composable
expect fun rememberAttachmentPicker(onPicked: (PickedFile) -> Unit): AttachmentPicker

internal object NoAttachmentPicker : AttachmentPicker {
    override val canCapture = false
    override val canPick = false
    override fun capture() = Unit
    override fun pick() = Unit
}
