package app.taallam.mobile.ui

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.media.MediaPlayer
import android.media.MediaRecorder
import android.os.Build
import android.os.SystemClock
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import app.taallam.mobile.feature.homework.PickedFile
import java.io.File

/** MediaRecorder to a private cache file; asks for the microphone the first time. The file is deleted once read. */
@Composable
actual fun rememberVoiceRecorder(onRecorded: (PickedFile, Int) -> Unit): VoiceRecorder {
    val context = LocalContext.current
    val recorder = remember { AndroidVoiceRecorder(context, onRecorded) }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted -> if (granted) recorder.begin() }
    recorder.askPermission = { permission.launch(Manifest.permission.RECORD_AUDIO) }
    DisposableEffect(recorder) { onDispose { recorder.cancel() } }
    return recorder
}

private class AndroidVoiceRecorder(private val context: Context, private val onRecorded: (PickedFile, Int) -> Unit) : VoiceRecorder {
    var askPermission: () -> Unit = {}
    private var media: MediaRecorder? = null
    private var file: File? = null
    private var startedAt = 0L
    override val canRecord = context.packageManager.hasSystemFeature(PackageManager.FEATURE_MICROPHONE)
    override var recording by mutableStateOf(false)
        private set

    override fun start() {
        if (context.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) begin() else askPermission()
    }

    fun begin() {
        if (recording) return
        val out = File.createTempFile("voice-", ".m4a", context.cacheDir)
        val r = if (Build.VERSION.SDK_INT >= 31) MediaRecorder(context) else @Suppress("DEPRECATION") MediaRecorder()
        try {
            r.setAudioSource(MediaRecorder.AudioSource.MIC)
            r.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4)
            r.setAudioEncoder(MediaRecorder.AudioEncoder.AAC)
            r.setAudioEncodingBitRate(32_000)
            r.setAudioSamplingRate(22_050)
            r.setMaxDuration(MAX_VOICE_MS)
            r.setOutputFile(out.absolutePath)
            r.setOnInfoListener { _, what, _ -> if (what == MediaRecorder.MEDIA_RECORDER_INFO_MAX_DURATION_REACHED) stop() }
            r.prepare()
            r.start()
        } catch (e: Exception) {
            r.release()
            out.delete()
            return
        }
        media = r
        file = out
        startedAt = SystemClock.elapsedRealtime()
        recording = true
    }

    override fun stop() {
        val r = media ?: return
        val out = file
        val duration = (SystemClock.elapsedRealtime() - startedAt).toInt().coerceAtMost(MAX_VOICE_MS)
        val ok = runCatching { r.stop() }.isSuccess // fails when stopped right after starting (no data)
        r.release()
        media = null
        file = null
        recording = false
        if (out != null) {
            if (ok && duration >= 500) onRecorded(PickedFile("voice-${System.currentTimeMillis()}.m4a", "audio/mp4", out.readBytes()), duration)
            out.delete()
        }
    }

    override fun cancel() {
        media?.let { runCatching { it.stop() }; it.release() }
        media = null
        file?.delete()
        file = null
        recording = false
    }
}

/** MediaPlayer over a private cache copy of the downloaded note. */
@Composable
actual fun rememberVoicePlayer(): VoicePlayer {
    val context = LocalContext.current
    val player = remember { AndroidVoicePlayer(context) }
    DisposableEffect(player) { onDispose { player.stop() } }
    return player
}

private class AndroidVoicePlayer(private val context: Context) : VoicePlayer {
    private var media: MediaPlayer? = null
    private var file: File? = null
    override val canPlay = true
    override var playingId by mutableStateOf<String?>(null)
        private set

    override fun play(id: String, bytes: ByteArray) {
        stop()
        val f = File.createTempFile("play-", ".m4a", context.cacheDir).also { it.writeBytes(bytes) }
        val p = MediaPlayer()
        try {
            p.setDataSource(f.absolutePath)
            p.setOnCompletionListener { stop() }
            p.prepare()
            p.start()
        } catch (e: Exception) {
            p.release()
            f.delete()
            return
        }
        media = p
        file = f
        playingId = id
    }

    override fun stop() {
        media?.let { runCatching { it.stop() }; it.release() }
        media = null
        file?.delete()
        file = null
        playingId = null
    }
}
