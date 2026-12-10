package app.taallam.identity.application

import app.taallam.identity.EnsureUser
import app.taallam.identity.ChatIdentity
import app.taallam.identity.IdentityApi
import app.taallam.identity.UserContact
import app.taallam.identity.domain.Consent
import app.taallam.identity.domain.ConsentPurpose
import app.taallam.identity.domain.Role
import app.taallam.identity.domain.RoleAssignment
import app.taallam.identity.domain.ScopeType
import app.taallam.identity.domain.SystemRoles
import app.taallam.identity.domain.UserAccount
import app.taallam.identity.domain.UserStatus
import app.taallam.identity.infrastructure.ConsentRepository
import app.taallam.identity.infrastructure.RoleAssignmentRepository
import app.taallam.identity.infrastructure.RoleRepository
import app.taallam.identity.infrastructure.UserRepository
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import dev.samstevens.totp.code.DefaultCodeGenerator
import dev.samstevens.totp.code.DefaultCodeVerifier
import dev.samstevens.totp.secret.DefaultSecretGenerator
import dev.samstevens.totp.time.SystemTimeProvider
import org.springframework.security.crypto.password.PasswordEncoder
import org.springframework.transaction.annotation.Transactional
import java.net.URLEncoder
import java.time.LocalDate
import java.util.UUID

open class IdentityService(
    private val users: UserRepository,
    private val roles: RoleRepository,
    private val assignments: RoleAssignmentRepository,
    private val consents: ConsentRepository,
    private val passwordEncoder: PasswordEncoder,
    private val encryptor: FieldEncryptor,
    private val audit: AuditTrail,
    private val contextCache: IdentityContextResolver,
    private val tenancy: app.taallam.tenancy.TenancyApi,
    private val clock: java.time.Clock,
) : IdentityApi {

    /** Seeds the system roles for the current tenant (idempotent). */
    @Transactional
    open fun seedSystemRoles() {
        SystemRoles.ALL.forEach { t ->
            if (roles.findByKeyAndDeletedAtIsNull(t.key) == null) {
                val permissions = if (t.key == "owner" && tenancy.tenantInfo(app.taallam.platform.context.TaallamContext.require().requireTenant())?.code == app.taallam.tenancy.TenancyApi.PLATFORM_CODE)
                    SystemRoles.PLATFORM_OWNER_PERMISSIONS else t.permissions
                roles.save(Role(t.key, t.name, system = true, requiresMfa = t.requiresMfa, permissions = permissions.toMutableSet()))
            }
        }
    }

    @Transactional
    override fun ensureUser(request: EnsureUser): UUID {
        val existing = request.phone?.let { users.findByPhoneAndDeletedAtIsNull(it) }
            ?: request.email?.let { users.findByEmailIgnoreCaseAndDeletedAtIsNull(it) }
            ?: request.loginCode?.let { users.findByLoginCodeAndDeletedAtIsNull(it) }
        if (existing != null) return existing.id
        // A person has one account. A student gets one with a login code on enrolment; a phone, an email or a password given
        // later completes it, so what is sent to the student reaches the account they actually sign in to.
        request.personId?.let { p -> users.findAllByPersonIdInAndDeletedAtIsNull(setOf(p)).firstOrNull { it.personType == request.personType && it.status != UserStatus.DISABLED } }?.let { own ->
            if ((request.phone != null && own.phone != null) || (request.email != null && own.email != null)) {
                throw app.taallam.kernel.ConflictException("person-has-account", "This person already has an account. Change it instead of adding another")
            }
            request.phone?.let { own.phone = it }
            request.email?.let { own.email = it }
            request.initialPassword?.takeIf { own.passwordHash == null }?.let { PasswordPolicy.validate(it); own.passwordHash = passwordEncoder.encode(it) }
            users.save(own)
            audit.record("user.contact-added", "User", own.id, after = mapOf("phone" to (request.phone != null), "email" to (request.email != null)))
            return own.id
        }
        val user = UserAccount(request.displayName, request.phone, request.email, request.loginCode, request.locale, request.personType, request.personId)
        request.initialPassword?.let { PasswordPolicy.validate(it); user.passwordHash = passwordEncoder.encode(it) }
        if (request.initialPassword == null) user.status = UserStatus.INVITED
        users.save(user)
        audit.record("user.created", "User", user.id, after = mapOf("displayName" to user.displayName, "personType" to user.personType?.name))
        return user.id
    }

    @Transactional
    override fun grantSystemRole(userId: UUID, roleKey: String, scopeType: ScopeType, scopeId: UUID?): UUID {
        val role = roles.findByKeyAndDeletedAtIsNull(roleKey) ?: run { seedSystemRoles(); roles.findByKeyAndDeletedAtIsNull(roleKey) }
            ?: throw NotFoundException("Role", roleKey)
        // Idempotent: importing or linking the same person twice must not stack identical assignments.
        val today = LocalDate.now(clock)
        assignments.findAllByUserIdAndDeletedAtIsNull(userId)
            .firstOrNull { it.roleId == role.id && it.scopeType == scopeType && it.scopeId == scopeId && it.isActiveOn(today) }
            ?.let { return it.id }
        return assign(userId, role.id, scopeType, scopeId, today, null).id
    }

    @Transactional(readOnly = true)
    override fun displayName(userId: UUID): String? = users.findById(userId).orElse(null)?.displayName

    @Transactional(readOnly = true)
    override fun contacts(userIds: Collection<UUID>): Map<UUID, UserContact> =
        if (userIds.isEmpty()) emptyMap()
        else users.findAllById(userIds.toSet()).filter { !it.isDeleted && (it.status == UserStatus.ACTIVE || it.status == UserStatus.INVITED) }
            .associate { it.id to UserContact(it.id, it.displayName, it.phone, it.email, it.locale) }

    @Transactional(readOnly = true)
    override fun findUsers(q: String, limit: Int): List<UUID> =
        q.trim().takeIf { it.length >= 2 }?.let { users.search(it) }.orEmpty()
            .filter { it.status != UserStatus.DISABLED }.take(limit.coerceIn(1, 100)).map { it.id }

    @Transactional(readOnly = true)
    override fun usersOfPersons(personIds: Collection<UUID>): Map<UUID, List<UUID>> {
        if (personIds.isEmpty()) return emptyMap()
        return users.findAllByPersonIdInAndDeletedAtIsNull(personIds.toSet())
            .filter { it.status != UserStatus.DISABLED }
            .groupBy({ it.personId!! }, { it.id })
    }

    @Transactional(readOnly = true)
    override fun chatIdentities(userIds: Collection<UUID>): Map<UUID, ChatIdentity> {
        if (userIds.isEmpty()) return emptyMap()
        val today = LocalDate.now(clock)
        val active = assignments.findAllByUserIdInAndDeletedAtIsNull(userIds.toSet()).filter { it.isActiveOn(today) }
        val keys = roles.findAllById(active.map { it.roleId }.toSet()).filter { !it.isDeleted }.associate { it.id to it.key }
        val byUser = active.groupBy { it.userId }
        return users.findAllById(userIds.toSet()).filter { !it.isDeleted && it.status != UserStatus.DISABLED }.associate { u ->
            u.id to ChatIdentity(u.id, u.displayName, byUser[u.id].orEmpty().mapNotNull { keys[it.roleId] }.toSet(), u.personType, u.personId)
        }
    }

    @Transactional(readOnly = true)
    override fun roleKeyOf(assignmentId: UUID): String? =
        assignments.findById(assignmentId).filter { !it.isDeleted }.flatMap { roles.findById(it.roleId) }.filter { !it.isDeleted }.map { it.key }.orElse(null)

    @Transactional(readOnly = true)
    override fun usersWithRoles(roleKeys: Set<String>, branchId: UUID?): Set<UUID> {
        val wanted = roleKeys.mapNotNull { roles.findByKeyAndDeletedAtIsNull(it) }.map { it.id }
        if (wanted.isEmpty()) return emptySet()
        val today = LocalDate.now(clock)
        return assignments.findAllByRoleIdInAndDeletedAtIsNull(wanted).filter { a ->
            a.isActiveOn(today) && (a.scopeType == ScopeType.TENANT || (branchId != null && a.scopeType == ScopeType.BRANCH && a.scopeId == branchId))
        }.map { it.userId }.toSet()
    }

    @Transactional(readOnly = true)
    override fun usersHoldingRoles(roleKeys: Set<String>): Set<UUID> {
        val wanted = roleKeys.mapNotNull { roles.findByKeyAndDeletedAtIsNull(it) }.map { it.id }
        val today = LocalDate.now(clock)
        return if (wanted.isEmpty()) emptySet() else assignments.findAllByRoleIdInAndDeletedAtIsNull(wanted).filter { it.isActiveOn(today) }.map { it.userId }.toSet()
    }

    @Transactional(readOnly = true)
    open fun searchUsers(q: String?): List<UserAccount> =
        q?.trim()?.takeIf { it.isNotEmpty() }?.let { users.search(it) } ?: users.findAllByDeletedAtIsNullOrderById()

    @Transactional(readOnly = true)
    open fun getUser(id: UUID): UserAccount = users.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("User", id) }

    @Transactional
    open fun updateUser(id: UUID, displayName: String?, phone: String?, email: String?, locale: String?, status: UserStatus?, expectedVersion: Long?): UserAccount {
        val u = getUser(id)
        if (expectedVersion != null && expectedVersion != u.version) throw org.springframework.dao.OptimisticLockingFailureException("stale")
        val before = mapOf("displayName" to u.displayName, "phone" to u.phone, "email" to u.email, "status" to u.status.name)
        displayName?.let { u.displayName = it }
        phone?.let { u.phone = it }
        email?.let { u.email = it }
        locale?.let { u.locale = it }
        status?.let { u.status = it }
        audit.record("user.updated", "User", u.id, before, mapOf("displayName" to u.displayName, "phone" to u.phone, "email" to u.email, "status" to u.status.name))
        return users.saveAndFlush(u)
    }

    @Transactional(readOnly = true)
    open fun listRoles(): List<Role> = roles.findAllByDeletedAtIsNullOrderByKey()

    @Transactional
    open fun createRole(key: String, name: LocalizedText, permissions: Set<String>, requiresMfa: Boolean): Role {
        if (roles.findByKeyAndDeletedAtIsNull(key) != null) throw ConflictException("role-key-taken", "Role $key exists")
        validatePermissions(permissions)
        val r = roles.save(Role(key, name, system = false, requiresMfa = requiresMfa, permissions = permissions.toMutableSet()))
        audit.record("role.created", "Role", r.id, after = mapOf("key" to key, "permissions" to permissions.sorted()))
        return r
    }

    @Transactional
    open fun updateRole(id: UUID, name: LocalizedText, permissions: Set<String>, requiresMfa: Boolean, expectedVersion: Long?): Role {
        val r = roles.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Role", id) }
        if (expectedVersion != null && expectedVersion != r.version) throw org.springframework.dao.OptimisticLockingFailureException("stale")
        if (r.system && r.key == SystemRoles.OWNER.key) throw DomainException("system-role-locked", "The owner role cannot be changed")
        validatePermissions(permissions)
        val before = r.permissions.sorted()
        r.name = name; r.requiresMfa = requiresMfa
        r.permissions.clear(); r.permissions.addAll(permissions)
        audit.record("role.updated", "Role", r.id, mapOf("permissions" to before), mapOf("permissions" to permissions.sorted()))
        contextCache.invalidateAll()
        return roles.saveAndFlush(r)
    }

    @Transactional
    open fun deleteRole(id: UUID) {
        val r = roles.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Role", id) }
        if (r.system) throw DomainException("system-role-locked", "System roles cannot be deleted")
        r.softDelete()
        audit.record("role.deleted", "Role", r.id)
        contextCache.invalidateAll()
    }

    @Transactional(readOnly = true)
    open fun assignmentsOf(userId: UUID): List<RoleAssignment> = assignments.findAllByUserIdAndDeletedAtIsNull(userId)

    @Transactional
    open fun assign(userId: UUID, roleId: UUID, scopeType: ScopeType, scopeId: UUID?, validFrom: LocalDate?, validTo: LocalDate?): RoleAssignment {
        getUser(userId)
        val role = roles.findById(roleId).filter { !it.isDeleted }.orElseThrow { NotFoundException("Role", roleId) }
        if (scopeType in setOf(ScopeType.BRANCH, ScopeType.DEPARTMENT) && scopeId == null) throw DomainException("scope-required", "$scopeType scope needs a scopeId")
        val a = assignments.save(RoleAssignment(userId, role.id, scopeType, scopeId, validFrom ?: LocalDate.now(clock), validTo))
        audit.record("role.assigned", "RoleAssignment", a.id, after = mapOf("userId" to userId, "role" to role.key, "scope" to scopeType.name, "scopeId" to scopeId))
        return a
    }

    @Transactional
    open fun revokeAssignment(id: UUID) {
        val a = assignments.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("RoleAssignment", id) }
        a.validTo = LocalDate.now(clock).minusDays(1)
        a.softDelete()
        audit.record("role.revoked", "RoleAssignment", a.id)
        contextCache.invalidateAll()
    }

    @Transactional(readOnly = true)
    open fun roleKeys(ids: Collection<UUID>): Map<UUID, Role> = roles.findAllById(ids).associateBy { it.id }

    // ── consents (C14)
    @Transactional(readOnly = true)
    open fun consentsOf(subjectUserId: UUID): List<Consent> = consents.findAllBySubjectUserIdOrderByGrantedAtDesc(subjectUserId)

    @Transactional
    open fun grantConsent(subjectUserId: UUID, purpose: ConsentPurpose, policyVersion: String): Consent {
        val c = consents.save(Consent(subjectUserId, TaallamContext.require().requireUser(), purpose, policyVersion))
        audit.record("consent.granted", "Consent", c.id, after = mapOf("subject" to subjectUserId, "purpose" to purpose.name))
        return c
    }

    @Transactional
    open fun revokeConsent(id: UUID) {
        val c = consents.findById(id).orElseThrow { NotFoundException("Consent", id) }
        if (c.grantedByUserId != TaallamContext.require().requireUser() && c.subjectUserId != TaallamContext.require().requireUser()) {
            throw NotFoundException("Consent", id)
        }
        c.revokedAt = java.time.Instant.now()
        audit.record("consent.revoked", "Consent", c.id)
    }

    // ── TOTP enrollment
    @Transactional
    open fun startTotpEnrollment(issuer: String): String {
        val user = getUser(TaallamContext.require().requireUser())
        val secret = DefaultSecretGenerator().generate()
        user.totpSecret = encryptor.encrypt(secret)
        user.mfaEnabled = false
        val label = URLEncoder.encode("$issuer:${user.email ?: user.phone ?: user.loginCode}", Charsets.UTF_8)
        return "otpauth://totp/$label?secret=$secret&issuer=${URLEncoder.encode(issuer, Charsets.UTF_8)}&digits=6&period=30"
    }

    @Transactional
    open fun confirmTotpEnrollment(code: String) {
        val user = getUser(TaallamContext.require().requireUser())
        val secret = encryptor.decrypt(user.totpSecret) ?: throw DomainException("mfa-not-started", "Start enrollment first")
        if (!DefaultCodeVerifier(DefaultCodeGenerator(), SystemTimeProvider()).isValidCode(secret, code)) throw DomainException("mfa-invalid", "Invalid code")
        user.mfaEnabled = true
        audit.record("auth.mfa-enabled", "User", user.id)
    }

    private fun validatePermissions(permissions: Set<String>) {
        val pattern = Regex("^(\\*|[a-z-]+(:(\\*|[a-z-]+)){0,2})$")
        permissions.forEach { require(pattern.matches(it)) { "Invalid permission $it" } }
    }
}
