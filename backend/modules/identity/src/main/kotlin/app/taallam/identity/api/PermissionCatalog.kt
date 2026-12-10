package app.taallam.identity.api

/** Canonical permission codes shown in the role editor. Kept in sync with x-permission values in the OpenAPI contract. */
object PermissionCatalog {
    val ALL: List<String> by lazy {
        javaClass.getResourceAsStream("/permissions.txt")!!.bufferedReader().readLines().map { it.trim() }.filter { it.isNotEmpty() && !it.startsWith("#") }
    }
}
