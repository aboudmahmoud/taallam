package app.taallam.mobile.offline

import java.io.File

/** One file per key in an app-private directory (Context.filesDir), written atomically through a temporary file. */
class FileLocalStore(private val dir: File) : LocalStore {
    init {
        dir.mkdirs()
    }

    private fun fileOf(key: String) = File(dir, key.replace(Regex("[^A-Za-z0-9._-]"), "_") + ".json")

    override fun read(key: String): String? = fileOf(key).takeIf { it.exists() }?.readText()

    override fun write(key: String, value: String) {
        val target = fileOf(key)
        val tmp = File(dir, target.name + ".tmp")
        tmp.writeText(value)
        if (!tmp.renameTo(target)) {
            target.delete()
            tmp.renameTo(target)
        }
    }

    override fun delete(key: String) {
        fileOf(key).delete()
    }

    override fun clear() {
        dir.listFiles()?.forEach { it.delete() }
    }
}
