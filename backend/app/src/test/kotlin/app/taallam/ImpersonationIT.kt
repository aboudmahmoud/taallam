package app.taallam

import app.taallam.testsupport.PlatformTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

/** AT-11.3: support sees an institution only with its consent, for a limited time, and everything done is on its audit log. */
class ImpersonationIT : PlatformTest() {
    @Test
    fun `denied without consent, allowed with it, audited and revocable`() {
        val op = operator()
        val owner = onboard(op, "imp-school", "SCHOOL", "+201000099050")
        val other = onboard(op, "imp-other", "TUTORING", "+201000099051")
        val s = seeded(owner)
        val child = createStudent(s, "طفل المدرسة")
        val tenantId = tenancy.findTenantIdByCode("imp-school").toString()

        // An operator's own token reaches no institution's data.
        assertThat(call("GET", "/api/v1/students/$child", token = op).status).isEqualTo(404)
        assertThat(call("POST", "/api/v1/support-access/requests", mapOf("tenantId" to tenantId, "reason" to "قصير", "durationMinutes" to 30), op).raw).contains("reason-required")
        val request = call("POST", "/api/v1/support-access/requests", mapOf("tenantId" to tenantId, "reason" to "مراجعة مشكلة في قوائم الطلاب", "durationMinutes" to 30), op).expect(201)
        val id = request.get("id").asString()
        assertThat(request.get("status").asString()).isEqualTo("PENDING")

        // Not before consent; not by the operator's own hand; not by another institution.
        assertThat(call("POST", "/api/v1/support-access/requests/$id/token", token = op).raw).contains("consent-required")
        assertThat(call("POST", "/api/v1/support-access/requests/$id/decision", mapOf("decision" to "APPROVE"), op).status).isEqualTo(404)
        assertThat(call("POST", "/api/v1/support-access/requests/$id/decision", mapOf("decision" to "APPROVE"), other).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/support-access/requests", token = other).expect(200)).isEmpty()

        val approved = call("POST", "/api/v1/support-access/requests/$id/decision", mapOf("decision" to "APPROVE"), owner).expect(200)
        assertThat(approved.get("status").asString()).isEqualTo("ACTIVE")
        val support = call("POST", "/api/v1/support-access/requests/$id/token", token = op).expect(200).get("accessToken").asString()
        assertThat(call("GET", "/api/v1/students/$child", token = support).expect(200).get("id").asString()).isEqualTo(child)

        // Even with consent: no accounts, no consents, no money, no approving itself, no platform.
        assertThat(call("POST", "/api/v1/users", mapOf("displayName" to "x", "phone" to "+201000099059"), support).status).isEqualTo(403)
        assertThat(call("GET", "/api/v1/conversations", token = support).status).isEqualTo(403)
        assertThat(call("POST", "/api/v1/fee-items", mapOf("code" to "X"), support).status).isEqualTo(403)
        assertThat(call("POST", "/api/v1/support-access/requests/$id/revoke", token = support).status).isEqualTo(403)
        assertThat(call("GET", "/api/v1/platform/tenants", token = support).status).isEqualTo(403)

        // Everything is on the institution's audit log, refusals included, and names the support session.
        val log = call("GET", "/api/v1/audit-events?limit=200", token = owner).expect(200).get("items").values().toList()
        val actions = log.map { it.get("action").asString() }
        assertThat(actions).contains("support-access.requested", "support-access.approve", "support-access.open")
        val made = log.filter { it.get("action").asString() == "support-access.request-made" }
        assertThat(made).hasSize(6).allMatch { it.get("supportSessionId").asString() == id }
        assertThat(made.map { it.get("after").get("path").asString() }).contains("/api/v1/students/$child", "/api/v1/conversations")
        assertThat(call("GET", "/api/v1/audit-events?limit=200", token = other).raw).doesNotContain(id)

        // Revoking works on the very next request, and the token cannot be had again.
        call("POST", "/api/v1/support-access/requests/$id/revoke", token = owner).expect(200)
        assertThat(call("GET", "/api/v1/students/$child", token = support).status).isIn(401, 403)
        assertThat(call("POST", "/api/v1/support-access/requests/$id/token", token = op).raw).contains("support-access-ended")
    }
}
