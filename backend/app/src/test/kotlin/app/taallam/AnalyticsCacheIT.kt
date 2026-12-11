package app.taallam

import app.taallam.testsupport.ChatTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

/** Kept report results are shared only between people who would get the same answer. */
class AnalyticsCacheIT : ChatTest() {
    @Test
    fun `a kept dashboard reaches only the same institution, scope and permissions`() {
        val a = chatSchool("cachea", 83)
        val b = chatSchool("cacheb", 84)
        fun at(token: String, kind: String = "institution") = call("GET", "/api/v1/dashboards/$kind", token = token).expect(200).get("generatedAt").asString()

        val first = at(a.ownerToken)
        assertThat(at(a.ownerToken)).isEqualTo(first)
        assertThat(at(a.supervisorToken)).isNotEqualTo(first)
        assertThat(at(b.ownerToken)).isNotEqualTo(first)

        // The owner's finance dashboard is kept; somebody without the permission is still refused, before and after.
        val finance = at(a.ownerToken, "finance")
        assertThat(call("GET", "/api/v1/dashboards/finance", token = a.teacherToken).status).isEqualTo(403)
        assertThat(at(a.ownerToken, "finance")).isEqualTo(finance)

        // Two students of one class open the same address and see their own figures.
        val mine = a.studentTokens.map { call("GET", "/api/v1/dashboards/me", token = it).expect(200).get("generatedAt").asString() }
        assertThat(mine.toSet()).hasSize(2)
        assertThat(call("GET", "/api/v1/dashboards/me?scopeId=${a.studentIds[1]}", token = a.studentTokens[0]).status).isEqualTo(404)
    }
}
