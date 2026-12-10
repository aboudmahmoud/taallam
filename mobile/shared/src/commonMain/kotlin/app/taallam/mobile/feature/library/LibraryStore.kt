package app.taallam.mobile.feature.library

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.ContentItem
import app.taallam.mobile.api.LocalizedText
import app.taallam.mobile.api.OfflinePackage
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.offline.LocalStore
import app.taallam.mobile.util.Sha256
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlin.io.encoding.Base64
import kotlin.io.encoding.ExperimentalEncodingApi
import kotlin.time.Clock

/** A lesson saved for reading without a connection: the published version and its files. */
@Serializable
data class SavedLesson(val pkg: OfflinePackage, val files: Map<String, String> = emptyMap(), val savedAt: String)

@Serializable
private data class SavedIndex(val ids: List<String> = emptyList())

/** What the reader shows; [images] are file id → bytes (downloaded, or fetched for an online read). */
data class Reader(
    val id: String,
    val title: LocalizedText,
    val kind: String,
    val body: JsonObject?,
    val videoUrl: String?,
    val images: Map<String, ByteArray>,
    val files: List<Pair<String, String>>,
    val saved: Boolean,
    val version: Int?,
)

data class LibraryState(
    val loading: Boolean = false,
    val items: List<ContentItem> = emptyList(),
    val saved: Set<String> = emptySet(),
    val reader: Reader? = null,
    val downloading: String? = null,
    val offline: Boolean = false,
    val error: String? = null,
)

sealed interface LibraryIntent {
    data object Load : LibraryIntent
    data class Open(val id: String) : LibraryIntent
    data class Download(val id: String) : LibraryIntent
    data class Remove(val id: String) : LibraryIntent
    data object Back : LibraryIntent
}

/**
 * Published lessons (R6.2) and reading them offline (R6.3). Downloading fetches the offline package and every file it
 * lists through the short-lived signed links, checks each file's SHA-256 and size, and saves the lot in the app's
 * private storage (cleared on sign-out). Saved lessons open without a connection.
 */
@OptIn(ExperimentalEncodingApi::class)
class LibraryStore(
    private val api: TaallamApi,
    private val local: LocalStore,
    private val scope: CoroutineScope,
    private val clock: Clock = Clock.System,
) {
    private val json = Json { ignoreUnknownKeys = true; encodeDefaults = true }
    private val _state = MutableStateFlow(LibraryState())
    val state: StateFlow<LibraryState> = _state

    private fun index(): List<String> = local.read(INDEX)?.let { runCatching { json.decodeFromString(SavedIndex.serializer(), it).ids }.getOrNull() } ?: emptyList()
    private fun saved(id: String): SavedLesson? = local.read("$PREFIX$id")?.let { runCatching { json.decodeFromString(SavedLesson.serializer(), it) }.getOrNull() }

    /** Saved lessons as list items, for when the list cannot be fetched. */
    private fun savedItems(): List<ContentItem> = index().mapNotNull { saved(it) }.map { ContentItem(it.pkg.contentId, it.pkg.title, it.pkg.kind, "", publishedVersion = it.pkg.version) }

    fun dispatch(intent: LibraryIntent) {
        when (intent) {
            LibraryIntent.Load -> {
                _state.update { it.copy(loading = true, error = null, saved = index().toSet(), items = it.items.ifEmpty { savedItems() }) }
                scope.launch { load() }
            }
            is LibraryIntent.Open -> scope.launch { open(intent.id) }
            is LibraryIntent.Download -> scope.launch { download(intent.id) }
            is LibraryIntent.Remove -> {
                local.delete("$PREFIX${intent.id}")
                local.write(INDEX, json.encodeToString(SavedIndex.serializer(), SavedIndex(index() - intent.id)))
                _state.update { s -> s.copy(saved = index().toSet(), reader = s.reader?.takeIf { it.id != intent.id }) }
            }
            LibraryIntent.Back -> _state.update { it.copy(reader = null) }
        }
    }

    private suspend fun load() {
        try {
            val page = api.content()
            _state.update { it.copy(loading = false, items = page.items, offline = false) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, offline = true, items = savedItems()) }
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, error = e.code) }
        }
    }

    private fun readerOf(s: SavedLesson): Reader {
        val bytes = s.files.mapValues { Base64.decode(it.value) }
        val images = s.pkg.assets.filter { it.mime.startsWith("image/") }.mapNotNull { a -> bytes[a.fileId]?.let { a.fileId to it } }.toMap()
        return Reader(s.pkg.contentId, s.pkg.title, s.pkg.kind, s.pkg.body, s.pkg.videoUrl, images, s.pkg.assets.filterNot { it.mime.startsWith("image/") }.map { it.fileId to it.fileName }, true, s.pkg.version)
    }

    private suspend fun open(id: String) {
        val stored = saved(id)
        if (stored != null) {
            _state.update { it.copy(reader = readerOf(stored), error = null) }
            // A newer published version replaces the saved copy when there is a connection.
            runCatching { api.contentItem(id) }.getOrNull()?.let { fresh ->
                if ((fresh.publishedVersion ?: 0) > stored.pkg.version) download(id)
            }
            return
        }
        try {
            val item = api.contentItem(id)
            val images = item.attachments.orEmpty().filter { it.mime.startsWith("image/") && it.url != null }
                .mapNotNull { a -> runCatching { a.fileId to api.download(a.url!!) }.getOrNull() }.toMap()
            _state.update {
                it.copy(
                    reader = Reader(item.id, item.title, item.kind, item.body, item.videoUrl, images,
                        item.attachments.orEmpty().filterNot { a -> a.mime.startsWith("image/") }.map { a -> a.fileId to a.fileName }, false, item.shownVersion ?: item.publishedVersion),
                    error = null,
                )
            }
        } catch (e: IOException) {
            _state.update { it.copy(offline = true, error = "network") }
        } catch (e: ApiException) {
            _state.update { it.copy(error = e.code) }
        }
    }

    private suspend fun download(id: String) {
        _state.update { it.copy(downloading = id, error = null) }
        try {
            val pkg = api.offlinePackage(id)
            val files = LinkedHashMap<String, String>()
            for (asset in pkg.assets) {
                if ((asset.size ?: 0) > MAX_FILE) throw ApiException(413, "file-too-large")
                val bytes = api.download(asset.url)
                if (bytes.size > MAX_FILE || (asset.size != null && bytes.size.toLong() != asset.size)) throw ApiException(422, "download-corrupt")
                if (asset.sha256 != null && Sha256.hex(bytes) != asset.sha256.lowercase()) throw ApiException(422, "download-corrupt")
                files[asset.fileId] = Base64.encode(bytes)
            }
            val lesson = SavedLesson(pkg, files, clock.now().toString())
            local.write("$PREFIX$id", json.encodeToString(SavedLesson.serializer(), lesson))
            if (id !in index()) local.write(INDEX, json.encodeToString(SavedIndex.serializer(), SavedIndex(index() + id)))
            _state.update { s -> s.copy(downloading = null, saved = index().toSet(), reader = s.reader?.let { r -> if (r.id == id) readerOf(lesson) else r }) }
        } catch (e: IOException) {
            _state.update { it.copy(downloading = null, offline = true, error = "network") }
        } catch (e: ApiException) {
            _state.update { it.copy(downloading = null, error = e.code) }
        }
    }

    companion object {
        private const val INDEX = "lessons-index"
        private const val PREFIX = "lesson-"

        /** Files bigger than this are read online only (private app storage on low-end phones is small). */
        const val MAX_FILE = 15L * 1024 * 1024
    }
}
