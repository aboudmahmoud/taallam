package app.taallam.communication.internal

import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.time.LocalTime

class PolicyEngineTest {
    private val policy = PolicyEngine.defaults()
    private val noon = LocalTime.of(12, 0)

    @Test
    fun `students may not message each other directly but may share a group`() {
        val d = PolicyEngine.direct(policy, "student", setOf("student"), noon)
        assertThat(d.allowed).isFalse()
        assertThat(d.reason).isEqualTo("chat-direct-not-allowed")
        assertThat(PolicyEngine.group(policy, "student", setOf("student"), noon).allowed).isTrue()
    }

    @Test
    fun `a student writes to a teacher in school hours only, and supervised`() {
        val day = PolicyEngine.direct(policy, "student", setOf("teacher"), LocalTime.of(16, 30))
        assertThat(day.allowed).isTrue()
        assertThat(day.supervised).isTrue()
        // 23:00 falls in the students' quiet hours as well as outside the rule's window.
        assertThat(PolicyEngine.direct(policy, "student", setOf("teacher"), LocalTime.of(23, 0)).reason).isEqualTo("chat-quiet-hours")
        assertThat(PolicyEngine.direct(policy, "student", setOf("teacher"), LocalTime.of(21, 30)).reason).isEqualTo("chat-outside-hours")
    }

    @Test
    fun `a parent writes to a teacher until nine in the evening`() {
        assertThat(PolicyEngine.direct(policy, "parent", setOf("teacher"), LocalTime.of(20, 59)).allowed).isTrue()
        assertThat(PolicyEngine.direct(policy, "parent", setOf("teacher"), LocalTime.of(23, 0)).reason).isEqualTo("chat-outside-hours")
        // Quiet hours are for students only.
        assertThat(PolicyEngine.canPostNow(policy, "parent", LocalTime.of(23, 0)).allowed).isTrue()
        assertThat(PolicyEngine.canPostNow(policy, "student", LocalTime.of(23, 0)).reason).isEqualTo("chat-quiet-hours")
    }

    @Test
    fun `staff talk freely and teacher-to-student chats are supervised`() {
        assertThat(PolicyEngine.direct(policy, "teacher", setOf("teacher"), LocalTime.of(2, 0))).isEqualTo(Decision(true))
        assertThat(PolicyEngine.direct(policy, "teacher", setOf("student"), noon).supervised).isTrue()
        assertThat(PolicyEngine.direct(policy, "owner", setOf("student"), noon).supervised).isFalse()
    }

    @Test
    fun `no rule means no, and a disabled policy blocks everything`() {
        assertThat(PolicyEngine.direct(policy, "parent", setOf("student"), noon)).isEqualTo(Decision.DENIED)
        assertThat(PolicyEngine.direct(policy.copy(enabled = false), "owner", setOf("teacher"), noon).reason).isEqualTo("chat-disabled")
    }

    @Test
    fun `windows may cross midnight`() {
        assertThat(PolicyEngine.within("21:00", "07:00", LocalTime.of(23, 0))).isTrue()
        assertThat(PolicyEngine.within("21:00", "07:00", LocalTime.of(6, 59))).isTrue()
        assertThat(PolicyEngine.within("21:00", "07:00", LocalTime.of(7, 0))).isFalse()
        assertThat(PolicyEngine.within("07:00", "21:00", LocalTime.of(21, 0))).isFalse()
        assertThat(PolicyEngine.within(null, null, LocalTime.MIDNIGHT)).isTrue()
    }

    @Test
    fun `invalid documents are reported field by field`() {
        val bad = policy.copy(retentionDays = 7, profanityAction = "DROP", rules = listOf(PolicyRule("", "teacher", true, fromTime = "25:00")))
        assertThat(PolicyEngine.problems(bad)).containsEntry("retentionDays", "too-short").containsEntry("profanityAction", "invalid")
            .containsEntry("rules[0]", "role-required").containsEntry("rules[0].fromTime", "invalid-time")
        assertThat(PolicyEngine.problems(policy)).isEmpty()
    }
}

class ProfanityTest {
    @Test
    fun `catches words with tashkeel, letter variants, repeats and attached particles`() {
        assertThat(Profanity.find("أنت غَبِيٌّ جدا", emptyList())).containsExactly("غبي")
        assertThat(Profanity.find("يا غبيييي", emptyList())).containsExactly("غبي")
        assertThat(Profanity.find("والغبي ذهب", emptyList())).containsExactly("غبي")
        assertThat(Profanity.find("قال للغبي", emptyList())).containsExactly("غبي")
        assertThat(Profanity.find("You are STUPID", emptyList())).containsExactly("stupid")
        assertThat(Profanity.find("please shut up now", emptyList())).containsExactly("shut up")
    }

    @Test
    fun `leaves ordinary words alone`() {
        assertThat(Profanity.find("الكلبشة والحيوانات في حديقة الحيوان", emptyList())).containsExactly("حيوان")
        assertThat(Profanity.find("مرحبا يا أستاذ، عندي سؤال في الواجب", emptyList())).isEmpty()
        assertThat(Profanity.find("وصلت", emptyList())).isEmpty()
    }

    @Test
    fun `school terms extend the list and masking keeps the length`() {
        assertThat(Profanity.find("هذا سخيف", listOf("سخيف"))).containsExactly("سخيف")
        assertThat(Profanity.mask("أنت غبي يا صاحبي", emptyList())).isEqualTo("أنت *** يا صاحبي")
    }
}
