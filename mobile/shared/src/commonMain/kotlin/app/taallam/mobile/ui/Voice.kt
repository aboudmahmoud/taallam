package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.feature.homework.PickedFile

/** Records a voice note (AAC in MP4, at most [MAX_VOICE_MS]); the result is sent as a VOICE chat message. */
interface VoiceRecorder {
    val canRecord: Boolean
    val recording: Boolean
    fun start()
    fun stop()
    fun cancel()
}

/** Plays a downloaded voice note. */
interface VoicePlayer {
    val canPlay: Boolean
    val playingId: String?
    fun play(id: String, bytes: ByteArray)
    fun stop()
}

const val MAX_VOICE_MS = 120_000

@Composable
expect fun rememberVoiceRecorder(onRecorded: (PickedFile, Int) -> Unit): VoiceRecorder

@Composable
expect fun rememberVoicePlayer(): VoicePlayer

internal object NoVoiceRecorder : VoiceRecorder {
    override val canRecord = false
    override val recording = false
    override fun start() = Unit
    override fun stop() = Unit
    override fun cancel() = Unit
}

internal object NoVoicePlayer : VoicePlayer {
    override val canPlay = false
    override val playingId: String? = null
    override fun play(id: String, bytes: ByteArray) = Unit
    override fun stop() = Unit
}
