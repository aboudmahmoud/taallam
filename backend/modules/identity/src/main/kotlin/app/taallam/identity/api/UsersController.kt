package app.taallam.identity.api

import app.taallam.identity.EnsureUser
import app.taallam.identity.application.IdentityService
import app.taallam.identity.domain.Consent
import app.taallam.identity.domain.ConsentPurpose
import app.taallam.identity.domain.PersonType
import app.taallam.identity.domain.Role
import app.taallam.identity.domain.RoleAssignment
import app.taallam.identity.domain.ScopeType
import app.taallam.identity.domain.UserAccount
import app.taallam.identity.domain.UserStatus
import app.taallam.kernel.LocalizedText
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.Authz
import app.taallam.platform.security.PermissionMatcher
import app.taallam.platform.security.RequiresPermission
import app.taallam.platform.web.Page
import jakarta.validation.Valid
import jakarta.validation.constraints.NotBlank
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class UserView(
    val id: UUID, val displayName: String, val phone: String?, val email: String?, val loginCode: String?, val locale: String,
    val status: String, val mfaEnabled: Boolean, val personType: String?, val personId: UUID?, val version: Long,
)

data class AssignmentWrite(val roleId: UUID, val scopeType: ScopeType, val scopeId: UUID? = null, val validFrom: LocalDate? = null, val validTo: LocalDate? = null)

data class UserCreateBody(
    @field:NotBlank val displayName: String,
    val phone: String? = null,
    val email: String? = null,
    val loginCode: String? = null,
    val locale: String = "ar",
    val personType: PersonType? = null,
    val personId: UUID? = null,
    val initialPassword: String? = null,
    val roles: List<AssignmentWrite> = emptyList(),
)

data class UserUpdateBody(val displayName: String? = null, val phone: String? = null, val email: String? = null, val locale: String? = null, val status: UserStatus? = null)

data class AssignmentView(val id: UUID, val userId: UUID, val roleId: UUID, val roleKey: String?, val scopeType: String, val scopeId: UUID?, val validFrom: LocalDate, val validTo: LocalDate?)

data class RoleView(val id: UUID, val key: String, val name: LocalizedText, val system: Boolean, val requiresMfa: Boolean, val permissions: List<String>, val version: Long)

data class RoleWrite(@field:NotBlank val key: String, val name: LocalizedText, val permissions: Set<String>, val requiresMfa: Boolean = false)

data class ConsentView(val id: UUID, val subjectUserId: UUID, val grantedByUserId: UUID, val purpose: String, val policyVersion: String, val grantedAt: Instant, val revokedAt: Instant?)

data class ConsentGrantBody(val subjectUserId: UUID, val purpose: ConsentPurpose, val policyVersion: String)

@RestController
@RequestMapping("/api/v1")
class UsersController(private val identity: IdentityService) {

    @GetMapping("/users")
    @RequiresPermission("identity:user:view")
    fun list(@RequestParam(required = false) q: String?, @RequestParam(required = false) cursor: String?, @RequestParam(defaultValue = "50") limit: Int): Page<UserView> {
        val all = identity.searchUsers(q)
        val start = cursor?.let { c -> all.indexOfFirst { it.id.toString() > c }.let { if (it < 0) all.size else it } } ?: 0
        val page = all.drop(start).take(limit.coerceIn(1, 200))
        return Page(page.map { it.toView() }, if (start + page.size < all.size) page.last().id.toString() else null)
    }

    @PostMapping("/users")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("identity:user:create")
    fun create(@Valid @RequestBody body: UserCreateBody): UserView {
        val id = identity.ensureUser(EnsureUser(body.displayName, body.phone, body.email, body.loginCode, body.initialPassword, body.locale, body.personType, body.personId))
        if (body.roles.isNotEmpty()) Authz.require("identity:role:assign")
        body.roles.forEach { identity.assign(id, it.roleId, it.scopeType, it.scopeId, it.validFrom, it.validTo) }
        return identity.getUser(id).toView()
    }

    @GetMapping("/users/{id}")
    @RequiresPermission("identity:user:view")
    fun get(@PathVariable id: UUID): UserView = identity.getUser(id).toView()

    @PatchMapping("/users/{id}")
    @RequiresPermission("identity:user:update")
    fun update(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody body: UserUpdateBody): UserView =
        identity.updateUser(id, body.displayName, body.phone, body.email, body.locale, body.status, ifMatch?.trim('"')?.toLongOrNull()).toView()

    @GetMapping("/users/{id}/role-assignments")
    @RequiresPermission("identity:role:view")
    fun assignments(@PathVariable id: UUID): List<AssignmentView> {
        val list = identity.assignmentsOf(id)
        val roles = identity.roleKeys(list.map { it.roleId })
        return list.map { it.toView(roles[it.roleId]?.key) }
    }

    @PostMapping("/users/{id}/role-assignments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("identity:role:assign")
    fun assign(@PathVariable id: UUID, @RequestBody body: AssignmentWrite): AssignmentView {
        guardEscalation(body.roleId)
        return identity.assign(id, body.roleId, body.scopeType, body.scopeId, body.validFrom, body.validTo).let { it.toView(identity.roleKeys(listOf(it.roleId))[it.roleId]?.key) }
    }

    @DeleteMapping("/role-assignments/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("identity:role:assign")
    fun revoke(@PathVariable id: UUID) = identity.revokeAssignment(id)

    @GetMapping("/roles")
    @RequiresPermission("identity:role:view")
    fun roles(): List<RoleView> = identity.listRoles().map { it.toView() }

    @PostMapping("/roles")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("identity:role:create")
    fun createRole(@Valid @RequestBody body: RoleWrite): RoleView {
        guardPermissions(body.permissions)
        return identity.createRole(body.key, body.name, body.permissions, body.requiresMfa).toView()
    }

    @PutMapping("/roles/{id}")
    @RequiresPermission("identity:role:update")
    fun updateRole(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @Valid @RequestBody body: RoleWrite): RoleView {
        guardPermissions(body.permissions)
        return identity.updateRole(id, body.name, body.permissions, body.requiresMfa, ifMatch?.trim('"')?.toLongOrNull()).toView()
    }

    @DeleteMapping("/roles/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("identity:role:delete")
    fun deleteRole(@PathVariable id: UUID) = identity.deleteRole(id)

    @GetMapping("/permissions")
    @RequiresPermission("identity:role:view")
    fun permissions(): List<String> = PermissionCatalog.ALL

    @GetMapping("/consents")
    @RequiresPermission("identity:consent:view")
    fun consents(@RequestParam(required = false) subjectUserId: UUID?): List<ConsentView> =
        identity.consentsOf(subjectUserId ?: TaallamContext.require().requireUser()).map { it.toView() }

    @PostMapping("/consents")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("identity:consent:grant")
    fun grant(@RequestBody body: ConsentGrantBody): ConsentView = identity.grantConsent(body.subjectUserId, body.purpose, body.policyVersion).toView()

    @PostMapping("/consents/{id}/revoke")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("identity:consent:grant")
    fun revokeConsent(@PathVariable id: UUID) = identity.revokeConsent(id)

    /** A user may only grant roles whose permissions they hold themselves (no privilege escalation). */
    private fun guardEscalation(roleId: UUID) {
        val role = identity.roleKeys(listOf(roleId))[roleId] ?: return
        guardPermissions(role.permissions)
    }

    private fun guardPermissions(perms: Collection<String>) {
        val mine = TaallamContext.require().permissions
        perms.forEach { p -> if (!PermissionMatcher.anyMatches(mine, p)) throw app.taallam.platform.security.AccessDeniedProblem(p) }
    }

    private fun UserAccount.toView() = UserView(id, displayName, phone, email, loginCode, locale, status.name, mfaEnabled, personType?.name, personId, version)
    private fun RoleAssignment.toView(key: String?) = AssignmentView(id, userId, roleId, key, scopeType.name, scopeId, validFrom, validTo)
    private fun Role.toView() = RoleView(id, key, name, system, requiresMfa, permissions.sorted(), version)
    private fun Consent.toView() = ConsentView(id, subjectUserId, grantedByUserId, purpose.name, policyVersion, grantedAt, revokedAt)
}
