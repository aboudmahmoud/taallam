package app.taallam.identity.infrastructure

import app.taallam.identity.domain.Consent
import app.taallam.identity.domain.OtpChallenge
import app.taallam.identity.domain.RefreshToken
import app.taallam.identity.domain.Role
import app.taallam.identity.domain.RoleAssignment
import app.taallam.identity.domain.UserAccount
import app.taallam.identity.domain.UserSession
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Query
import java.time.Instant
import java.util.UUID

interface UserRepository : JpaRepository<UserAccount, UUID> {
    fun findByPhoneAndDeletedAtIsNull(phone: String): UserAccount?
    fun findByEmailIgnoreCaseAndDeletedAtIsNull(email: String): UserAccount?
    fun findByLoginCodeAndDeletedAtIsNull(code: String): UserAccount?

    fun findAllByDeletedAtIsNullOrderById(): List<UserAccount>

    fun findAllByPersonIdInAndDeletedAtIsNull(personIds: Collection<UUID>): List<UserAccount>

    @Query("select u from UserAccount u where u.deletedAt is null and (lower(u.displayName) like lower(concat('%', :q, '%')) or u.phone like concat('%', :q, '%') or lower(u.email) like lower(concat('%', :q, '%'))) order by u.id")
    fun search(q: String): List<UserAccount>
}

interface RoleRepository : JpaRepository<Role, UUID> {
    fun findByKeyAndDeletedAtIsNull(key: String): Role?
    fun findAllByDeletedAtIsNullOrderByKey(): List<Role>
}

interface RoleAssignmentRepository : JpaRepository<RoleAssignment, UUID> {
    fun findAllByUserIdAndDeletedAtIsNull(userId: UUID): List<RoleAssignment>
    fun findAllByUserIdInAndDeletedAtIsNull(userIds: Collection<UUID>): List<RoleAssignment>
    fun findAllByRoleIdInAndDeletedAtIsNull(roleIds: Collection<UUID>): List<RoleAssignment>
}

interface SessionRepository : JpaRepository<UserSession, UUID> {
    fun findAllByUserIdAndRevokedAtIsNullAndExpiresAtAfter(userId: UUID, now: Instant): List<UserSession>
}

interface RefreshTokenRepository : JpaRepository<RefreshToken, UUID> {
    fun findByTokenHash(hash: String): RefreshToken?
}

interface OtpRepository : JpaRepository<OtpChallenge, UUID> {
    fun countByDestinationAndCreatedAtAfter(destination: String, since: Instant): Long
}

interface ConsentRepository : JpaRepository<Consent, UUID> {
    fun findAllBySubjectUserIdOrderByGrantedAtDesc(subjectUserId: UUID): List<Consent>
}
