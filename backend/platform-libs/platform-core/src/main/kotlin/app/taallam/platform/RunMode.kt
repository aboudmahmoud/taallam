package app.taallam.platform

/**
 * How much the sign-in is guarded (`taallam.mode`, ADR-0024). Tenant isolation, permissions and encryption are the same in
 * every mode; a server that says nothing runs as [PRODUCTION].
 */
enum class RunMode {
    /** One tap signs in to an account of the demonstration institutions, with nothing to type. */
    STAGE,

    /** The sign-in of production without its guards: the code is shown on the screen, and there are no limits, locks or two-factor codes. */
    BETA,

    /** Every guard is on, and the server does not start without its keys. */
    PRODUCTION;

    val guarded: Boolean get() = this == PRODUCTION

    companion object {
        fun of(value: String): RunMode =
            entries.firstOrNull { it.name.equals(value.trim(), ignoreCase = true) } ?: error("taallam.mode is '$value'; it must be stage, beta or production")
    }
}
