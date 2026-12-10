package app.taallam.addons.internal

import app.taallam.academic.AcademicApi
import app.taallam.finance.StaffLeave
import app.taallam.finance.StaffLeaveDays
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.people.StaffInfo
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.security.Authz
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.util.UUID

data class LeaveRequestDto(
    val id: UUID? = null, val staffId: UUID? = null, val staffName: LocalizedText? = null, val kind: String, val from: LocalDate, val to: LocalDate, val workingDays: Int? = null,
    val reason: String? = null, val status: String? = null, val comment: String? = null, val mine: Boolean? = null,
)

data class LeaveDecision(val decision: String, val comment: String? = null)
data class LeaveBalanceDto(val staffId: UUID, val year: Int, val annualDays: Int, val used: Int, val pending: Int, val remaining: Int)
data class HrSettingsDto(val annualDays: Int)

/**
 * M34 HR: staff ask for leave, someone else approves it, and payroll reads the approved days. Working days leave out the
 * weekend and the branch's holidays; the annual entitlement counts working days per calendar year.
 */
@Service
@Transactional
class LeaveService(
    private val jdbc: JdbcTemplate, private val access: AddonAccess, private val people: PeopleApi, private val academic: AcademicApi,
    private val notifications: NotificationApi, private val audit: AuditTrail,
) : StaffLeave {
    private data class Row(
        val id: UUID, val staffId: UUID, val branchId: UUID, val kind: String, val from: LocalDate, val to: LocalDate, val days: Int, val reason: String?, val status: String, val comment: String?,
    )

    private fun rows(tail: String, vararg args: Any): List<Row> = jdbc.query(
        "select id, staff_id, branch_id, kind, from_on, to_on, working_days, reason, status, comment from addon_hr.leave_request $tail",
        { rs, _ ->
            Row(
                rs.uuid("id")!!, rs.uuid("staff_id")!!, rs.uuid("branch_id")!!, rs.getString("kind"), rs.day("from_on")!!, rs.day("to_on")!!, rs.getInt("working_days"),
                rs.getString("reason"), rs.getString("status"), rs.getString("comment"),
            )
        },
        *args,
    )

    private fun dto(list: List<Row>): List<LeaveRequestDto> {
        val staff = people.staff(list.map { it.staffId }.distinct())
        val me = access.staffId()
        return list.map { LeaveRequestDto(it.id, it.staffId, staff[it.staffId]?.fullName, it.kind, it.from, it.to, it.days, it.reason, it.status, it.comment, it.staffId == me) }
    }

    /** Approvers see their branches; everyone else sees their own requests. */
    @Transactional(readOnly = true)
    fun list(status: String?): List<LeaveRequestDto> {
        val me = access.staffId()
        val approver = Authz.has("addons:hr:approve")
        return dto(
            rows("order by (status = 'PENDING') desc, from_on desc limit 1000").filter { (status == null || it.status == status) && (it.staffId == me || approver && access.inBranch(it.branchId)) },
        )
    }

    private fun workingDays(branchId: UUID, from: LocalDate, to: LocalDate): Set<LocalDate> {
        val weekend = access.weekend()
        val holidays = academic.events(branchId, from, to).filter { it.kind == "HOLIDAY" }
        return from.datesUntil(to.plusDays(1)).toList().filter { d -> d.dayOfWeek.value !in weekend && holidays.none { !d.isBefore(it.startsOn) && !d.isAfter(it.endsOn) } }.toSet()
    }

    private fun annualDaysIn(staff: StaffInfo, year: Int, statuses: Set<String>, except: UUID? = null): Int = rows(
        "where staff_id = ? and kind = 'ANNUAL' and from_on <= ? and to_on >= ?", staff.id, LocalDate.of(year, 12, 31), LocalDate.of(year, 1, 1),
    ).filter { it.status in statuses && it.id != except }.sumOf { r -> workingDays(staff.branchId, r.from, r.to).count { it.year == year } }

    @Transactional(readOnly = true)
    fun settings(): HrSettingsDto = HrSettingsDto(jdbc.queryForList("select annual_days from addon_hr.setting", Int::class.java).firstOrNull() ?: 21)

    fun saveSettings(b: HrSettingsDto): HrSettingsDto {
        if (b.annualDays !in 0..365) throw DomainException("invalid-days", "The yearly leave is 0 to 365 days")
        jdbc.update("insert into addon_hr.setting (tenant_id, annual_days) values (?, ?) on conflict (tenant_id) do update set annual_days = excluded.annual_days", tenant(), b.annualDays)
        audit.record("hr.settings.update", "HrSettings", null, after = mapOf("annualDays" to b.annualDays))
        return settings()
    }

    /** The staff member a request or balance is about: oneself, or (for approvers) someone in their branches. */
    private fun subject(staffId: UUID?): StaffInfo {
        val me = access.staffId()
        val id = staffId ?: me ?: throw DomainException("staff-required", "Your account has no staff record. Choose the staff member")
        val s = people.staff(listOf(id))[id]
        if (s == null || id != me && !(Authz.has("addons:hr:approve") && access.inBranch(s.branchId))) throw NotFoundException("Staff", id)
        return s
    }

    @Transactional(readOnly = true)
    fun balance(staffId: UUID?, year: Int?): LeaveBalanceDto {
        val s = subject(staffId)
        val y = year ?: access.today().year
        val entitled = settings().annualDays
        val used = annualDaysIn(s, y, setOf("APPROVED"))
        val pending = annualDaysIn(s, y, setOf("PENDING"))
        return LeaveBalanceDto(s.id, y, entitled, used, pending, entitled - used)
    }

    fun request(b: LeaveRequestDto): LeaveRequestDto {
        val s = subject(b.staffId)
        if (b.kind !in KINDS) throw DomainException("invalid-kind", "Unknown leave kind ${b.kind}")
        if (b.to.isBefore(b.from) || ChronoUnit.DAYS.between(b.from, b.to) > 365) throw DomainException("invalid-range", "Check the leave dates")
        if (b.kind == "OTHER" && b.reason.isNullOrBlank()) throw DomainException("reason-required", "Say what the leave is for")
        // One request at a time per person, so two sent together cannot overlap.
        jdbc.query("select pg_advisory_xact_lock(hashtextextended(?, 0))", { _ -> }, "leave:${s.id}")
        if (rows("where staff_id = ? and status in ('PENDING', 'APPROVED') and from_on <= ? and to_on >= ?", s.id, b.to, b.from).isNotEmpty()) throw ConflictException("leave-overlaps", "There is already a request for some of these days")
        val days = workingDays(s.branchId, b.from, b.to)
        if (days.isEmpty()) throw DomainException("no-working-days", "These days are already off")
        if (b.kind == "ANNUAL") requireBalance(s, days, null)
        val id = Ids.newId()
        jdbc.update(
            "insert into addon_hr.leave_request (id, tenant_id, staff_id, branch_id, kind, from_on, to_on, working_days, reason, created_at, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), s.id, s.branchId, b.kind, b.from, b.to, days.size, b.reason?.trim()?.take(500), ts(access.now()), user(),
        )
        audit.record("hr.leave.request", "LeaveRequest", id, after = mapOf("kind" to b.kind, "from" to b.from, "to" to b.to))
        return dto(rows("where id = ?", id)).single()
    }

    private fun requireBalance(s: StaffInfo, days: Set<LocalDate>, except: UUID?) {
        val entitled = settings().annualDays
        days.groupBy { it.year }.forEach { (year, d) ->
            val left = entitled - annualDaysIn(s, year, setOf("APPROVED", "PENDING"), except)
            if (d.size > left) throw DomainException("leave-balance", "Only $left days of annual leave are left in $year", mapOf("remaining" to maxOf(0, left), "year" to year))
        }
    }

    private fun locked(id: UUID): Row = rows("where id = ? for update", id).firstOrNull() ?: throw NotFoundException("LeaveRequest", id)

    fun review(id: UUID, b: LeaveDecision): LeaveRequestDto {
        val r = locked(id)
        if (!access.inBranch(r.branchId)) throw NotFoundException("LeaveRequest", id)
        if (r.staffId == access.staffId()) throw DomainException("self-approval", "Someone else must decide your leave")
        if (r.status != "PENDING") throw ConflictException("already-decided", "The request is ${r.status}")
        val status = when (b.decision) {
            "APPROVE" -> "APPROVED"
            "REJECT" -> "REJECTED"
            else -> throw DomainException("invalid-decision", "Approve or reject the request")
        }
        if (status == "REJECTED" && b.comment.isNullOrBlank()) throw DomainException("comment-required", "Say why the request is rejected")
        val s = people.staff(listOf(r.staffId))[r.staffId]
        if (status == "APPROVED" && r.kind == "ANNUAL" && s != null) requireBalance(s, workingDays(r.branchId, r.from, r.to), r.id)
        jdbc.update("update addon_hr.leave_request set status = ?, decided_at = ?, decided_by = ?, comment = ? where id = ?", status, ts(access.now()), user(), b.comment?.trim()?.take(500), id)
        audit.record("hr.leave.review", "LeaveRequest", id, before = mapOf("status" to "PENDING"), after = mapOf("status" to status))
        s?.userId?.let {
            notifications.notify(
                NotificationRequest(
                    listOf(it), "hr.leave-decided", NotificationCategory.SYSTEM,
                    mapOf("from" to r.from.toString(), "to" to r.to.toString(), "status" to if (status == "APPROVED") "تمت الموافقة" else "مرفوض"), dedupKey = "leave:$id:$status",
                ),
            )
        }
        return dto(rows("where id = ?", id)).single()
    }

    /** The requester withdraws a request that is waiting, or an approved leave that has not started. */
    fun cancel(id: UUID): LeaveRequestDto {
        val r = locked(id)
        if (r.staffId != access.staffId() && !(Authz.has("addons:hr:approve") && access.inBranch(r.branchId))) throw NotFoundException("LeaveRequest", id)
        if (r.status != "PENDING" && !(r.status == "APPROVED" && r.from.isAfter(access.today()))) throw ConflictException("leave-started", "This leave can no longer be cancelled")
        jdbc.update("update addon_hr.leave_request set status = 'CANCELLED', decided_at = ?, decided_by = ? where id = ?", ts(access.now()), user(), id)
        audit.record("hr.leave.cancel", "LeaveRequest", id, before = mapOf("status" to r.status))
        return dto(rows("where id = ?", id)).single()
    }

    /** For payroll, which divides a month's base by 30: every calendar day of the leave counts, weekends included. */
    @Transactional(readOnly = true)
    override fun approved(from: LocalDate, to: LocalDate): List<StaffLeaveDays> =
        rows("where status = 'APPROVED' and from_on <= ? and to_on >= ?", to, from).map { r ->
            StaffLeaveDays(r.staffId, r.kind != "UNPAID", maxOf(r.from, from).datesUntil(minOf(r.to, to).plusDays(1)).toList().toSet())
        }

    private companion object {
        val KINDS = setOf("ANNUAL", "SICK", "UNPAID", "MATERNITY", "OTHER")
    }
}
