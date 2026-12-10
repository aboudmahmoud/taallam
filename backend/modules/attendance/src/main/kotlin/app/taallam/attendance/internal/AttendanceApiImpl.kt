package app.taallam.attendance.internal

import app.taallam.attendance.AttendanceApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import java.time.LocalDate
import java.util.UUID

@Component
class AttendanceApiImpl(private val jdbc: JdbcTemplate) : AttendanceApi {
    override fun sessionsTaught(from: LocalDate, to: LocalDate): Map<UUID, Int> = counts(
        """select teacher_id k, count(*) n from attendance.session
           where deleted_at is null and teacher_id is not null and on_date between ? and ? group by teacher_id""",
        from, to,
    )

    override fun staffAbsences(from: LocalDate, to: LocalDate): Map<UUID, Set<LocalDate>> = jdbc.query(
        "select staff_id, on_date from attendance.staff_attendance where deleted_at is null and status = 'ABSENT' and on_date between ? and ?",
        { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getDate(2).toLocalDate() }, from, to,
    ).groupBy({ it.first }, { it.second }).mapValues { it.value.toSet() }

    override fun staffStatusCounts(staffId: UUID, from: LocalDate, to: LocalDate): Map<String, Int> = jdbc.query(
        """select status, count(*) n from attendance.staff_attendance
           where deleted_at is null and staff_id = ? and on_date between ? and ? group by status""",
        { rs, _ -> rs.getString(1) to rs.getInt(2) }, staffId, from, to,
    ).toMap()

    private fun counts(sql: String, from: LocalDate, to: LocalDate): Map<UUID, Int> =
        jdbc.query(sql, { rs, _ -> rs.getObject("k", UUID::class.java) to rs.getInt("n") }, from, to).toMap()
}
