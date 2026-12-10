package app.taallam.tenancy.infrastructure

import app.taallam.tenancy.domain.Branch
import app.taallam.tenancy.domain.FeatureFlag
import app.taallam.tenancy.domain.Tenant
import org.springframework.data.jpa.repository.JpaRepository
import java.util.UUID

interface TenantRepository : JpaRepository<Tenant, UUID> {
    fun findByCode(code: String): Tenant?
}

interface BranchRepository : JpaRepository<Branch, UUID> {
    fun findAllByDeletedAtIsNullOrderByCode(): List<Branch>
    fun existsByCodeAndDeletedAtIsNull(code: String): Boolean
}

interface FeatureFlagRepository : JpaRepository<FeatureFlag, UUID> {
    fun findAllByOrderByFlagKey(): List<FeatureFlag>
    fun findByFlagKey(flagKey: String): FeatureFlag?
}
