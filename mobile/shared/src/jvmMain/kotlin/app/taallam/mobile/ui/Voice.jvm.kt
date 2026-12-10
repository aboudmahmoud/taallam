package app.taallam.mobile.ui

import androidx.compose.runtime.Composable
import app.taallam.mobile.feature.homework.PickedFile

/** No recorder or player wired on this platform yet: the microphone and play buttons are hidden (see docs/PROGRESS.md). */
@Composable
actual fun rememberVoiceRecorder(onRecorded: (PickedFile, Int) -> Unit): VoiceRecorder = NoVoiceRecorder

@Composable
actual fun rememberVoicePlayer(): VoicePlayer = NoVoicePlayer
