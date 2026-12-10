package app.taallam.mobile.offline

/**
 * Small key → text storage for offline copies (timetable, rosters) and the pending op queue. Platform implementations
 * keep data in the app's private sandbox (Android app files, iOS user defaults), which the OS encrypts at rest with the
 * device lock. Everything is cleared on sign-out (minors' data does not outlive the session on a shared device).
 */
interface LocalStore {
    fun read(key: String): String?
    fun write(key: String, value: String)
    fun delete(key: String)
    fun clear()
}

/** In-memory store: tests, and platforms without persistent storage wired. */
class MemoryLocalStore : LocalStore {
    private val data = mutableMapOf<String, String>()
    override fun read(key: String): String? = data[key]
    override fun write(key: String, value: String) {
        data[key] = value
    }
    override fun delete(key: String) {
        data.remove(key)
    }
    override fun clear() = data.clear()
}
