package app.taallam.addons.internal

import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.security.Authz
import org.springframework.dao.DuplicateKeyException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.time.Duration
import java.time.Instant
import java.util.UUID
import kotlin.math.asin
import kotlin.math.cos
import kotlin.math.pow
import kotlin.math.sin
import kotlin.math.sqrt

data class StopDto(val id: UUID? = null, val name: String, val lat: Double, val lng: Double, val ordinal: Int? = null, val studentIds: List<UUID> = emptyList())

data class RouteDto(
    val id: UUID? = null, val branchId: UUID? = null, val name: LocalizedText, val vehiclePlate: String? = null, val driverStaffId: UUID? = null, val supervisorStaffId: UUID? = null,
    val capacity: Int? = null, val stops: List<StopDto>,
    /** The trip under way, if any, and whether the caller drives it. */
    val activeTripId: UUID? = null, val canDrive: Boolean = false,
)

data class TripBody(val direction: String)
data class TripDto(val id: UUID, val routeId: UUID, val direction: String, val startedAt: Instant, val endedAt: Instant?)
data class PositionDto(val lat: Double, val lng: Double, val speedKmh: Double? = null, val heading: Double? = null, val at: Instant)
data class EtaDto(val stopId: UUID, val eta: Instant)
data class LivePositionDto(val position: PositionDto?, val etas: List<EtaDto>)

/** Arrival estimates from the last position: straight-line distances stretched to road length, at the bus's recent speed. */
object Eta {
    private const val ROAD_FACTOR = 1.3
    private const val DEFAULT_KMH = 25.0
    private const val MIN_KMH = 10.0
    private const val DWELL_SECONDS = 45L
    const val ARRIVED_METERS = 150.0

    fun meters(aLat: Double, aLng: Double, bLat: Double, bLng: Double): Double {
        val dLat = Math.toRadians(bLat - aLat)
        val dLng = Math.toRadians(bLng - aLng)
        val h = sin(dLat / 2).pow(2) + cos(Math.toRadians(aLat)) * cos(Math.toRadians(bLat)) * sin(dLng / 2).pow(2)
        return 2 * 6_371_000.0 * asin(sqrt(h))
    }

    /** [remaining] stops in the order the bus visits them; [speeds] are recent readings in km/h (standing still is ignored). */
    fun estimate(from: PositionDto, remaining: List<StopDto>, speeds: List<Double>): List<EtaDto> {
        val moving = speeds.filter { it > 3 }.sorted()
        val kmh = maxOf(MIN_KMH, if (moving.isEmpty()) DEFAULT_KMH else moving[moving.size / 2])
        var lat = from.lat
        var lng = from.lng
        var at = from.at
        return remaining.map { s ->
            at = at.plusSeconds((meters(lat, lng, s.lat, s.lng) * ROAD_FACTOR / (kmh / 3.6)).toLong())
            lat = s.lat
            lng = s.lng
            EtaDto(s.id!!, at).also { at = at.plusSeconds(DWELL_SECONDS) }
        }
    }
}

/**
 * M34 transport (C9): routes with stops and riders; the driver's app posts positions, families see their own bus and stop only.
 * Positions are kept for a week, then deleted: they show where children are.
 */
@Service
@Transactional
class TransportService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi,
    private val notifications: NotificationApi, private val audit: AuditTrail,
) {
    private data class Row(val id: UUID, val branchId: UUID, val name: LocalizedText, val plate: String?, val driver: UUID?, val supervisor: UUID?, val capacity: Int?)

    private fun rows(where: String = "", vararg args: Any): List<Row> = jdbc.query(
        "select id, branch_id, name::text as name, vehicle_plate, driver_staff_id, supervisor_staff_id, capacity from addon_transport.route where deleted_at is null $where order by created_at",
        { rs, _ ->
            Row(rs.uuid("id")!!, rs.uuid("branch_id")!!, json.text(rs.getString("name")), rs.getString("vehicle_plate"), rs.uuid("driver_staff_id"), rs.uuid("supervisor_staff_id"), rs.getObject("capacity") as Int?)
        },
        *args,
    )

    private fun stops(routeId: UUID): List<StopDto> {
        val riders = jdbc.query("select stop_id, student_id from addon_transport.rider where route_id = ?", { rs, _ -> rs.uuid("stop_id")!! to rs.uuid("student_id")!! }, routeId).groupBy({ it.first }, { it.second })
        return jdbc.query("select id, name, lat, lng, ordinal from addon_transport.stop where route_id = ? order by ordinal", { rs, _ ->
            val id = rs.uuid("id")!!
            StopDto(id, rs.getString("name"), rs.getDouble("lat"), rs.getDouble("lng"), rs.getInt("ordinal"), riders[id].orEmpty())
        }, routeId)
    }

    private fun drives(r: Row): Boolean = Authz.has("addons:transport:drive") && access.staffId().let { it != null && (it == r.driver || it == r.supervisor) }

    private fun activeTrip(routeId: UUID): UUID? =
        jdbc.queryForList("select id from addon_transport.trip where route_id = ? and ended_at is null and started_at > ?", UUID::class.java, routeId, ts(access.now().minus(MAX_TRIP))).firstOrNull()

    /** The route as the caller may see it: a family sees its own children's stops only, never who else rides. Null when none of it is theirs. */
    private fun visible(r: Row): RouteDto? {
        val family = access.family()
        val stops = stops(r.id)
        val shown = if (family == null) {
            if (!access.inBranch(r.branchId)) return null
            stops
        } else {
            stops.mapNotNull { s -> s.studentIds.filter { it in family }.takeIf { it.isNotEmpty() }?.let { s.copy(studentIds = it) } }.ifEmpty { return null }
        }
        return RouteDto(r.id, r.branchId, r.name, r.plate, r.driver, r.supervisor, r.capacity, shown, activeTrip(r.id), drives(r))
    }

    @Transactional(readOnly = true)
    fun list(): List<RouteDto> = rows().mapNotNull(::visible)

    fun save(id: UUID?, b: RouteDto): RouteDto {
        val branch = if (id == null) access.branch(b.branchId) else row(id).also { access.requireBranch(it.branchId) }.branchId
        if (b.stops.isEmpty() || b.stops.size > 60) throw DomainException("stops-required", "A route has 1 to 60 stops")
        if (b.stops.any { it.name.isBlank() || it.lat !in -90.0..90.0 || it.lng !in -180.0..180.0 }) throw DomainException("invalid-stop", "Each stop needs a name and a place on the map")
        val riders = b.stops.flatMap { it.studentIds }
        if (riders.size != riders.toSet().size) throw DomainException("student-twice", "A student is on two stops")
        if (b.capacity != null && (b.capacity < 1 || riders.size > b.capacity)) throw DomainException("bus-full", "The bus has fewer seats than riders")
        val branches = people.studentBranches(riders)
        riders.firstOrNull { branches[it] != branch }?.let { throw NotFoundException("Student", it) }
        val staff = people.staff(listOfNotNull(b.driverStaffId, b.supervisorStaffId))
        listOfNotNull(b.driverStaffId, b.supervisorStaffId).firstOrNull { it !in staff }?.let { throw NotFoundException("Staff", it) }
        val rid = id ?: Ids.newId()
        val now = ts(access.now())
        val name = json.writeValueAsString(b.name)
        if (id == null) {
            jdbc.update(
                "insert into addon_transport.route (id, tenant_id, branch_id, name, vehicle_plate, driver_staff_id, supervisor_staff_id, capacity, created_at, created_by, updated_at) values (?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?)",
                rid, tenant(), branch, name, b.vehiclePlate?.trim(), b.driverStaffId, b.supervisorStaffId, b.capacity, now, user(), now,
            )
        } else {
            if (activeTrip(rid) != null) throw ConflictException("trip-active", "The bus is on a trip. Change the route after it ends")
            jdbc.update(
                "update addon_transport.route set name = ?::jsonb, vehicle_plate = ?, driver_staff_id = ?, supervisor_staff_id = ?, capacity = ?, updated_at = ? where id = ?",
                name, b.vehiclePlate?.trim(), b.driverStaffId, b.supervisorStaffId, b.capacity, now, rid,
            )
            jdbc.update("delete from addon_transport.stop where route_id = ?", rid)   // riders go with their stops
        }
        val other = if (riders.isEmpty()) null else jdbc.queryForList("select student_id from addon_transport.rider where student_id in (${marks(riders.size)})", UUID::class.java, *riders.toTypedArray()).firstOrNull()
        if (other != null) throw ConflictException("student-has-route", "A student already rides another bus", mapOf("studentId" to other))
        b.stops.forEachIndexed { i, s ->
            val sid = Ids.newId()
            jdbc.update("insert into addon_transport.stop (id, tenant_id, route_id, name, lat, lng, ordinal) values (?, ?, ?, ?, ?, ?, ?)", sid, tenant(), rid, s.name.trim(), s.lat, s.lng, i + 1)
            s.studentIds.forEach { jdbc.update("insert into addon_transport.rider (tenant_id, student_id, route_id, stop_id) values (?, ?, ?, ?)", tenant(), it, rid, sid) }
        }
        audit.record(if (id == null) "transport.route.create" else "transport.route.update", "BusRoute", rid, after = mapOf("stops" to b.stops.size, "riders" to riders.size))
        return visible(row(rid))!!
    }

    fun delete(id: UUID) {
        access.requireBranch(row(id).branchId)
        if (activeTrip(id) != null) throw ConflictException("trip-active", "The bus is on a trip")
        jdbc.update("delete from addon_transport.rider where route_id = ?", id)
        jdbc.update("update addon_transport.route set deleted_at = ? where id = ?", ts(access.now()), id)
        audit.record("transport.route.delete", "BusRoute", id)
    }

    private fun row(id: UUID): Row = rows("and id = ?", id).firstOrNull() ?: throw NotFoundException("BusRoute", id)

    private fun requireDriver(r: Row) {
        if (!drives(r)) throw ForbiddenException("not-the-driver", "Only the driver or supervisor of this bus runs its trips")
    }

    /** Starts a trip; asking again while one runs returns the running one. */
    fun start(routeId: UUID, b: TripBody): TripDto {
        val r = row(routeId)
        requireDriver(r)
        if (b.direction !in setOf("TO_SCHOOL", "FROM_SCHOOL")) throw DomainException("invalid-direction", "The trip goes to or from school")
        activeTrip(routeId)?.let { return trip(it) }
        val now = access.now()
        jdbc.update("update addon_transport.trip set ended_at = ? where route_id = ? and ended_at is null", ts(now), routeId)
        jdbc.update("delete from addon_transport.position where at < ?", ts(now.minus(KEEP)))
        jdbc.update("delete from addon_transport.stop_visit where at < ?", ts(now.minus(KEEP)))
        val id = Ids.newId()
        try {
            jdbc.update("insert into addon_transport.trip (id, tenant_id, route_id, direction, started_at, started_by) values (?, ?, ?, ?, ?, ?)", id, tenant(), routeId, b.direction, ts(now), user())
        } catch (e: DuplicateKeyException) {
            throw ConflictException("trip-active", "The trip was just started from another device")
        }
        audit.record("transport.trip.start", "BusTrip", id, after = mapOf("routeId" to routeId, "direction" to b.direction))
        return trip(id)
    }

    private fun trip(id: UUID): TripDto = jdbc.query(
        "select id, route_id, direction, started_at, ended_at from addon_transport.trip where id = ?",
        { rs, _ -> TripDto(rs.uuid("id")!!, rs.uuid("route_id")!!, rs.getString("direction"), rs.at("started_at")!!, rs.at("ended_at")) }, id,
    ).firstOrNull() ?: throw NotFoundException("BusTrip", id)

    fun end(tripId: UUID): TripDto {
        val t = trip(tripId)
        requireDriver(row(t.routeId))
        jdbc.update("update addon_transport.trip set ended_at = ? where id = ? and ended_at is null", ts(access.now()), tripId)
        return trip(tripId)
    }

    /** Positions from the driver's phone; repeats are ignored, so a phone that was offline can send what it saved. */
    fun post(tripId: UUID, positions: List<PositionDto>) {
        val t = trip(tripId)
        val r = row(t.routeId)
        requireDriver(r)
        if (t.endedAt != null || t.startedAt.isBefore(access.now().minus(MAX_TRIP))) throw ConflictException("trip-ended", "The trip has ended")
        if (positions.size > 500) throw DomainException("too-many-positions", "Send at most 500 positions at a time")
        val limit = access.now().plusSeconds(120)
        val good = positions.filter { it.lat in -90.0..90.0 && it.lng in -180.0..180.0 && !it.at.isAfter(limit) && !it.at.isBefore(t.startedAt.minusSeconds(120)) }
        val stops = stops(r.id)
        good.forEach { p ->
            jdbc.update(
                "insert into addon_transport.position (tenant_id, trip_id, at, lat, lng, speed_kmh, heading) values (?, ?, ?, ?, ?, ?, ?) on conflict do nothing",
                tenant(), tripId, ts(p.at), p.lat, p.lng, p.speedKmh, p.heading,
            )
            stops.filter { Eta.meters(p.lat, p.lng, it.lat, it.lng) <= Eta.ARRIVED_METERS }.forEach {
                jdbc.update("insert into addon_transport.stop_visit (tenant_id, trip_id, stop_id, at) values (?, ?, ?, ?) on conflict do nothing", tenant(), tripId, it.id, ts(p.at))
            }
        }
        announce(t, r, stops)
    }

    /** Tells the families of a stop once per trip that the bus is a few minutes away. */
    private fun announce(t: TripDto, r: Row, stops: List<StopDto>) {
        val live = live(t, stops)
        val from = live.position ?: return
        val byId = stops.associateBy { it.id }
        live.etas.filter { !it.eta.isAfter(from.at.plus(NEAR)) }.forEach { e ->
            val stop = byId.getValue(e.stopId)
            val users = people.guardianUsers(stop.studentIds).values.flatten().distinct()
            if (users.isEmpty()) return@forEach
            notifications.notify(
                NotificationRequest(
                    users, "transport.bus-near", NotificationCategory.SYSTEM,
                    mapOf("route.name" to r.name.ar, "stop.name" to stop.name, "minutes" to maxOf(1, Duration.between(from.at, e.eta).toMinutes()).toString()),
                    dedupKey = "bus:${t.id}:${e.stopId}", deepLink = "taallam://bus",
                ),
            )
        }
    }

    private fun live(t: TripDto, stops: List<StopDto>): LivePositionDto {
        val last = jdbc.query(
            "select lat, lng, speed_kmh, heading, at from addon_transport.position where trip_id = ? order by at desc limit 8",
            { rs, _ -> PositionDto(rs.getDouble("lat"), rs.getDouble("lng"), (rs.getObject("speed_kmh") as Number?)?.toDouble(), (rs.getObject("heading") as Number?)?.toDouble(), rs.at("at")!!) }, t.id,
        )
        val position = last.firstOrNull() ?: return LivePositionDto(null, emptyList())
        val visited = jdbc.queryForList("select stop_id from addon_transport.stop_visit where trip_id = ?", UUID::class.java, t.id).toSet()
        val order = if (t.direction == "TO_SCHOOL") stops else stops.reversed()
        // A stop the bus drove past without coming close counts as passed too.
        val remaining = order.drop(order.indexOfLast { it.id in visited } + 1)
        return LivePositionDto(position, Eta.estimate(position, remaining, last.mapNotNull { it.speedKmh }))
    }

    @Transactional(readOnly = true)
    fun position(tripId: UUID): LivePositionDto {
        val t = trip(tripId)
        val r = row(t.routeId)
        val mine = visible(r)?.stops?.map { it.id }?.toSet() ?: throw NotFoundException("BusTrip", tripId)
        if (t.endedAt != null) return LivePositionDto(null, emptyList())
        val live = live(t, stops(r.id))
        // Other stops are other children's homes: their times stay private.
        return live.copy(etas = live.etas.filter { it.stopId in mine })
    }

    private companion object {
        val MAX_TRIP: Duration = Duration.ofHours(4)
        val KEEP: Duration = Duration.ofDays(7)
        val NEAR: Duration = Duration.ofMinutes(5)
    }
}
