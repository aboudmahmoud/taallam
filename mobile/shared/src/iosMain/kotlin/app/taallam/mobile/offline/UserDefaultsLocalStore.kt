package app.taallam.mobile.offline

import platform.Foundation.NSUserDefaults

/** Keeps offline copies in the app's own user defaults, under a common prefix so sign-out can remove them all. */
class UserDefaultsLocalStore(private val defaults: NSUserDefaults = NSUserDefaults.standardUserDefaults) : LocalStore {
    private val prefix = "taallam.offline."
    private val index = "${prefix}keys"

    private fun keys(): Set<String> = defaults.stringForKey(index)?.split('\n')?.filter { it.isNotEmpty() }?.toSet() ?: emptySet()

    override fun read(key: String): String? = defaults.stringForKey(prefix + key)

    override fun write(key: String, value: String) {
        defaults.setObject(value, forKey = prefix + key)
        defaults.setObject((keys() + key).joinToString("\n"), forKey = index)
    }

    override fun delete(key: String) {
        defaults.removeObjectForKey(prefix + key)
        defaults.setObject((keys() - key).joinToString("\n"), forKey = index)
    }

    override fun clear() {
        keys().forEach { defaults.removeObjectForKey(prefix + it) }
        defaults.removeObjectForKey(index)
    }
}
