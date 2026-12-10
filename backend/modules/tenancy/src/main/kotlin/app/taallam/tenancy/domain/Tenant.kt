package app.taallam.tenancy.domain

import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.AuditedEntity
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.dbJson
import jakarta.persistence.AttributeConverter
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Converter
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import tools.jackson.module.kotlin.readValue
import java.util.UUID

/** Exposed to other modules as part of [app.taallam.tenancy.TenantInfo]. */
@org.springframework.modulith.NamedInterface("model")
enum class InstitutionType { NURSERY, SCHOOL, TUTORING, UNIVERSITY }
enum class TenantStatus { PROVISIONING, ACTIVE, SUSPENDED, ARCHIVED }
enum class Deployment { SHARED, DEDICATED, ONPREM }

/** Tenant-level configuration (M1). Stored as one jsonb document; validated on every change. */
@org.springframework.modulith.NamedInterface("model")
data class TenantSettings(
    val currency: String = "EGP",
    val defaultLocale: String = "ar",
    val timeZone: String = "Africa/Cairo",
    val weekendDays: List<Int> = listOf(5, 6),
    val weekStartDay: Int = 6,
    val numeralStyle: String = "LATIN",
    val hijriDisplay: Boolean = false,
    val primaryColor: String = "#0F6E56",
    val secondaryColor: String = "#F2A541",
    val logoFileId: UUID? = null,
    val documentHeader: Map<String, Any?>? = null,
    val documentFooter: Map<String, Any?>? = null,
    val studentCodePattern: String = "{YY}{BRANCH}{SEQ:5}",
    val rankVisibleToParents: Boolean = false,
    val appealWindowDays: Int = 7,
    val appealFeeMinor: Long = 0,
    val absenceNotificationDelayMinutes: Int = 15,
    val loginMethods: List<String> = listOf("PASSWORD", "PHONE_OTP", "STUDENT_CODE"),
) {
    init {
        app.taallam.kernel.CurrencyCode(currency)
        require(defaultLocale in setOf("ar", "en")) { "defaultLocale must be ar or en" }
        require(runCatching { java.time.ZoneId.of(timeZone) }.isSuccess) { "Unknown time zone $timeZone" }
        require(weekendDays.all { it in 1..7 }) { "weekendDays must be ISO days 1..7" }
        require(weekStartDay in 1..7) { "weekStartDay must be 1..7" }
        require(numeralStyle in setOf("LATIN", "ARABIC_INDIC")) { "numeralStyle must be LATIN or ARABIC_INDIC" }
        require(Regex("^#[0-9A-Fa-f]{6}$").matches(primaryColor) && Regex("^#[0-9A-Fa-f]{6}$").matches(secondaryColor)) { "Colors must be #RRGGBB" }
        require(appealWindowDays in 0..90) { "appealWindowDays must be 0..90" }
        require(appealFeeMinor >= 0) { "appealFeeMinor must be >= 0" }
        require(absenceNotificationDelayMinutes in 0..240) { "absenceNotificationDelayMinutes must be 0..240" }
    }
}

@Converter
class TenantSettingsConverter : AttributeConverter<TenantSettings, String> {
    override fun convertToDatabaseColumn(attribute: TenantSettings): String = dbJson.writeValueAsString(attribute)
    override fun convertToEntityAttribute(dbData: String): TenantSettings = dbJson.readValue(dbData)
}

/** The institution that buys Ta'allam. Platform-level row: it is the tenant, so it is not tenant-filtered. */
@Entity
@Table(name = "tenant", schema = "tenancy")
class Tenant(
    @Column(nullable = false, unique = true, updatable = false)
    val code: String,

    @Convert(converter = LocalizedTextConverter::class)
    @ColumnTransformer(write = "?::jsonb")
    @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,

    @Enumerated(EnumType.STRING)
    @Column(name = "institution_type", nullable = false)
    val institutionType: InstitutionType,

    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    var deployment: Deployment = Deployment.SHARED,

    @Convert(converter = TenantSettingsConverter::class)
    @ColumnTransformer(write = "?::jsonb")
    @Column(nullable = false, columnDefinition = "jsonb")
    var settings: TenantSettings = TenantSettings(),

    @Column(name = "plan_key")
    var planKey: String? = null,

    id: UUID = Ids.newId(),
) : AuditedEntity(id) {
    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    var status: TenantStatus = TenantStatus.PROVISIONING

    init {
        require(Regex("^[a-z0-9-]{3,40}$").matches(code)) { "Tenant code must be 3-40 lowercase letters, digits or dashes" }
    }

    fun activate() { status = TenantStatus.ACTIVE }
    fun suspend() { status = TenantStatus.SUSPENDED }
}

@Entity
@Table(name = "branch", schema = "tenancy")
class Branch(
    @Column(nullable = false)
    var code: String,

    @Convert(converter = LocalizedTextConverter::class)
    @ColumnTransformer(write = "?::jsonb")
    @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,

    @Convert(converter = LocalizedTextConverter::class)
    @ColumnTransformer(write = "?::jsonb")
    @Column(columnDefinition = "jsonb")
    var address: LocalizedText? = null,

    var phone: String? = null,
) : TenantEntity()

@Entity
@Table(name = "feature_flag", schema = "tenancy")
class FeatureFlag(
    @Column(name = "flag_key", nullable = false)
    val flagKey: String,
    @Column(nullable = false)
    var enabled: Boolean,
) : TenantEntity()

/** Modules that can be toggled per tenant. Core modules are always on. */
object Features {
    val ALL = listOf(
        "admissions", "curriculum", "content", "homework", "scheduling", "attendance", "support", "questions", "exams",
        "online-exams", "grading", "appeals", "finance", "online-payments", "chat", "notifications-sms", "notifications-whatsapp",
        "tutoring", "analytics", "teacher-evaluation", "nursery", "university", "transport", "library", "inventory", "hr",
        "canteen", "events", "certificates", "forms", "liveclass", "ai",
    )

    fun defaultsFor(type: InstitutionType): Map<String, Boolean> {
        val on = when (type) {
            InstitutionType.SCHOOL -> setOf("admissions", "curriculum", "content", "homework", "scheduling", "attendance", "support",
                "questions", "exams", "online-exams", "grading", "appeals", "finance", "online-payments", "chat", "analytics", "teacher-evaluation")
            InstitutionType.NURSERY -> setOf("admissions", "scheduling", "attendance", "support", "finance", "online-payments", "chat", "nursery", "analytics")
            InstitutionType.TUTORING -> setOf("content", "homework", "scheduling", "attendance", "questions", "exams", "online-exams", "grading",
                "finance", "online-payments", "chat", "tutoring", "analytics")
            InstitutionType.UNIVERSITY -> setOf("admissions", "curriculum", "content", "homework", "scheduling", "attendance", "support", "questions",
                "exams", "online-exams", "grading", "appeals", "finance", "online-payments", "chat", "analytics", "teacher-evaluation", "university")
        }
        return ALL.associateWith { it in on }
    }
}
