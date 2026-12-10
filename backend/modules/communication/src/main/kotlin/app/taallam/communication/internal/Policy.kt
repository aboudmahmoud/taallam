package app.taallam.communication.internal

import java.time.LocalTime

/** One line of the policy matrix (R24.1): may [senderRole] write to [recipientRole], directly, when, and supervised? */
data class PolicyRule(
    val senderRole: String,
    val recipientRole: String,
    val allowed: Boolean,
    val supervised: Boolean = false,
    val directAllowed: Boolean = true,
    val fromTime: String? = null,
    val toTime: String? = null,
)

data class PolicyQuietHours(val from: String? = null, val to: String? = null, val appliesToRoles: List<String> = emptyList())

/** Contract schema ChatPolicy. */
data class ChatPolicyDto(
    val enabled: Boolean = true,
    val retentionDays: Int = 365,
    val quietHours: PolicyQuietHours? = null,
    val profanityTerms: List<String> = emptyList(),
    val profanityAction: String = "BLOCK",
    val rules: List<PolicyRule> = emptyList(),
    /** Roles whose members watch supervised conversations of their branch (as read-only observers). */
    val supervisorRoles: List<String> = listOf("supervisor"),
    val version: Long = 0,
)

/** Outcome of a policy check; [reason] is the problem code when not allowed. */
data class Decision(val allowed: Boolean, val supervised: Boolean = false, val reason: String? = null) {
    companion object {
        val DENIED = Decision(false, reason = "chat-policy-denied")
    }
}

/**
 * The chat policy engine (R24.1, pure). Roles are role keys; `*` in a rule matches any role. A pair of users may talk
 * when some rule for the sender's role and one of the recipient's roles allows it at [now] (school-local time); with no
 * matching rule the answer is no. Time windows may cross midnight ("21:00"–"07:00").
 */
object PolicyEngine {
    val STAFF = listOf("owner", "branch-manager", "supervisor", "teacher", "accountant", "registrar")

    /** The defaults every school starts with; the owner edits them (R24.1). */
    fun defaults(): ChatPolicyDto {
        val rules = ArrayList<PolicyRule>()
        STAFF.forEach { s -> STAFF.forEach { r -> rules += PolicyRule(s, r, allowed = true) } }
        STAFF.forEach { s ->
            rules += PolicyRule(s, "parent", allowed = true)
            rules += PolicyRule(s, "student", allowed = true, supervised = s == "teacher")
            rules += PolicyRule(s, "external-learner", allowed = true, supervised = s == "teacher")
        }
        rules += PolicyRule("parent", "teacher", allowed = true, fromTime = "07:00", toTime = "21:00")
        listOf("owner", "branch-manager", "supervisor", "accountant", "registrar").forEach { rules += PolicyRule("parent", it, allowed = true) }
        rules += PolicyRule("student", "teacher", allowed = true, supervised = true, fromTime = "07:00", toTime = "21:00")
        rules += PolicyRule("student", "supervisor", allowed = true)
        rules += PolicyRule("external-learner", "teacher", allowed = true, supervised = true, fromTime = "07:00", toTime = "21:00")
        // Classmates meet in class groups, not in private.
        rules += PolicyRule("student", "student", allowed = true, directAllowed = false)
        rules += PolicyRule("parent", "parent", allowed = true, directAllowed = false)
        return ChatPolicyDto(rules = rules, quietHours = PolicyQuietHours("22:00", "06:00", listOf("student")))
    }

    /** May a user with [senderRole] write directly (one to one) to a user holding [recipientRoles]? */
    fun direct(policy: ChatPolicyDto, senderRole: String, recipientRoles: Set<String>, now: LocalTime): Decision =
        pair(policy, senderRole, recipientRoles, now, direct = true)

    /** May the sender be in a group with this member (group creation; R24.1 still applies, but direct-only limits do not)? */
    fun group(policy: ChatPolicyDto, senderRole: String, recipientRoles: Set<String>, now: LocalTime): Decision =
        pair(policy, senderRole, recipientRoles, now, direct = false)

    private fun pair(policy: ChatPolicyDto, senderRole: String, recipientRoles: Set<String>, now: LocalTime, direct: Boolean): Decision {
        if (!policy.enabled) return Decision(false, reason = "chat-disabled")
        quiet(policy, senderRole, now)?.let { return it }
        val candidates = policy.rules.filter { r -> matches(r.senderRole, senderRole) && recipientRoles.any { matches(r.recipientRole, it) } }
        if (candidates.isEmpty()) return Decision.DENIED
        val usable = candidates.filter { it.allowed && (!direct || it.directAllowed) }
        if (usable.isEmpty()) return Decision(false, reason = if (direct && candidates.any { it.allowed }) "chat-direct-not-allowed" else "chat-policy-denied")
        val inHours = usable.filter { within(it.fromTime, it.toTime, now) }
        if (inHours.isEmpty()) return Decision(false, reason = "chat-outside-hours")
        // Prefer an unsupervised permission; supervision applies when every usable rule asks for it.
        return Decision(true, supervised = inHours.all { it.supervised })
    }

    /** Whether the sender may post at all at [now] (quiet hours for their role). */
    fun canPostNow(policy: ChatPolicyDto, senderRole: String, now: LocalTime): Decision =
        if (!policy.enabled) Decision(false, reason = "chat-disabled") else quiet(policy, senderRole, now) ?: Decision(true)

    private fun quiet(policy: ChatPolicyDto, role: String, now: LocalTime): Decision? {
        val q = policy.quietHours ?: return null
        if (q.from == null || q.to == null || q.appliesToRoles.none { matches(it, role) }) return null
        return if (within(q.from, q.to, now)) Decision(false, reason = "chat-quiet-hours") else null
    }

    private fun matches(pattern: String, role: String) = pattern == "*" || pattern == role

    /** [from] inclusive, [to] exclusive; a window that ends before it starts crosses midnight; no window means always. */
    fun within(from: String?, to: String?, now: LocalTime): Boolean {
        if (from.isNullOrBlank() || to.isNullOrBlank()) return true
        val f = LocalTime.parse(from)
        val t = LocalTime.parse(to)
        return if (f <= t) !now.isBefore(f) && now.isBefore(t) else !now.isBefore(f) || now.isBefore(t)
    }

    /** Checks a policy document before it is saved; returns problems as field → code. */
    fun problems(p: ChatPolicyDto): Map<String, String> {
        val out = LinkedHashMap<String, String>()
        if (p.retentionDays < 30) out["retentionDays"] = "too-short"
        if (p.profanityAction !in setOf("BLOCK", "MASK", "FLAG")) out["profanityAction"] = "invalid"
        fun time(field: String, v: String?) {
            if (v != null && runCatching { LocalTime.parse(v) }.isFailure) out[field] = "invalid-time"
        }
        time("quietHours.from", p.quietHours?.from)
        time("quietHours.to", p.quietHours?.to)
        p.rules.forEachIndexed { i, r ->
            if (r.senderRole.isBlank() || r.recipientRole.isBlank()) out["rules[$i]"] = "role-required"
            time("rules[$i].fromTime", r.fromTime)
            time("rules[$i].toTime", r.toTime)
        }
        if (p.profanityTerms.size > 2000) out["profanityTerms"] = "too-many"
        return out
    }
}

/**
 * Profanity filter (R24.3). Text and terms are compared after the same Arabic normalization as search (tashkeel and
 * tatweel removed, alef forms, ى and ة unified, lower case) and on whole words, so "الغبي" with or without tashkeel
 * is caught while ordinary words containing the letters are not. Repeated letters ("غبيييي") are collapsed.
 */
object Profanity {
    /** A small built-in list in both languages; schools extend it in the chat policy. */
    val BUILT_IN = listOf("غبي", "حمار", "حيوان", "تافه", "كلب", "حقير", "stupid", "idiot", "dumb", "loser", "shut up")

    private val TASHKEEL = Regex("[\\u064B-\\u065F\\u0670\\u0640]")
    private val REPEATS = Regex("(\\p{L})\\1{2,}")
    private val WORD = Regex("[\\p{L}\\p{N}]+")

    fun normalize(s: String): String {
        val folded = TASHKEEL.replace(s.lowercase(), "")
            .map { c ->
                when (c) {
                    'أ', 'إ', 'آ', 'ٱ' -> 'ا'
                    'ى' -> 'ي'
                    'ة' -> 'ه'
                    else -> c
                }
            }.joinToString("")
        return REPEATS.replace(folded, "$1")
    }

    /** Terms found in [text] (normalized forms), considering the built-in list and the school's [extra] terms. */
    fun find(text: String, extra: List<String>): List<String> {
        val words = WORD.findAll(normalize(text)).map { it.value }.toList()
        val joined = " " + words.joinToString(" ") + " "
        return terms(extra).filter { term -> if (term.contains(' ')) joined.contains(" $term ") else words.any { hits(it, term) } }
    }

    /** Replaces every word that carries a listed term with asterisks of the same length. */
    fun mask(text: String, extra: List<String>): String {
        val single = terms(extra).filter { !it.contains(' ') }
        return WORD.replace(text) { m -> val w = normalize(m.value); if (single.any { hits(w, it) }) "*".repeat(m.value.length) else m.value }
    }

    private fun terms(extra: List<String>) = (BUILT_IN + extra).map { normalize(it).trim() }.filter { it.isNotEmpty() }.distinct()

    /**
     * Whether [word] is [term] itself or [term] with the article and the attached particles Arabic writes before a word
     * (و، ف، ب، ل; ل + ال is written لل): "الغبي", "والغبي", "للغبي" all carry "غبي"; "غبية" does not.
     */
    private fun hits(word: String, term: String): Boolean {
        if (word == term || word == "ال$term") return true
        if (word.startsWith("لل") && word.substring(2) == term) return true
        if (word.length > term.length && word[0] in "وفبل") {
            val rest = word.substring(1)
            return rest == term || rest == "ال$term"
        }
        return false
    }
}
