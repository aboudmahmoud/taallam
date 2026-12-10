package app.taallam.booking.internal

import app.taallam.booking.TutoringSessionInfo
import app.taallam.booking.TutoringSessions
import app.taallam.kernel.LocalizedText
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import java.util.UUID

@Component
class SessionLinks(private val jdbc: JdbcTemplate, private val json: JsonMapper) : TutoringSessions {
    override fun session(id: UUID): TutoringSessionInfo? {
        val learners = jdbc.queryForList(
            "select learner_id from booking.booking where session_id = ? and deleted_at is null and status in ('CONFIRMED', 'ATTENDED')", UUID::class.java, id,
        ).filterNotNull()
        return jdbc.query(
            """select o.branch_id, o.teacher_id, o.title::text, s.starts_at, s.ends_at from booking.session s join booking.offering o on o.id = s.offering_id
               where s.id = ? and s.deleted_at is null and s.status = 'SCHEDULED'""",
            { rs, _ ->
                TutoringSessionInfo(
                    id, rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), json.readValue(rs.getString(3), LocalizedText::class.java),
                    rs.getTimestamp(4).toInstant(), rs.getTimestamp(5).toInstant(), learners,
                )
            },
            id,
        ).firstOrNull()
    }

    override fun setOnlineUrl(id: UUID, url: String?) {
        jdbc.update("update booking.session set online_url = ?, version = version + 1, updated_at = now() where id = ? and deleted_at is null", url, id)
    }
}
