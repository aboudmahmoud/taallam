package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.classes.ClassesIntent
import app.taallam.mobile.feature.classes.ClassesStore
import app.taallam.mobile.feature.people.StudentsIntent
import app.taallam.mobile.feature.people.StudentsStore
import app.taallam.mobile.ui.permits
import app.taallam.mobile.ui.studentsTitle
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.my_children
import app.taallam.mobile.resources.students_title
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.headersOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertContentEquals
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertNull
import kotlin.test.assertTrue

class PeopleStoresTest {
    private val png = byteArrayOf(0x89.toByte(), 0x50, 0x4E, 0x47, 1, 2, 3)

    private fun api(requests: MutableList<HttpRequestData>, route: (String) -> Pair<HttpStatusCode, Any>): TaallamApi {
        val engine = MockEngine { request ->
            requests += request
            val (status, body) = route("${request.method.value} ${request.url.encodedPath}")
            when (body) {
                is ByteArray -> respond(body, status, headersOf(HttpHeaders.ContentType, "image/png"))
                else -> respond(body.toString(), status, headersOf(HttpHeaders.ContentType, "application/json"))
            }
        }
        val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
        return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
    }

    @Test
    fun parentSeesChildrenThenProfileThenSignedCard() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val api = api(requests) { route ->
            when (route) {
                "GET /api/v1/students" -> HttpStatusCode.OK to """{"items":[{"id":"s1","studentCode":"26MAIN00001","fullName":{"ar":"يوسف"},"className":{"ar":"الأول أ"},"hasMedicalAlert":true}]}"""
                "GET /api/v1/students/s1" -> HttpStatusCode.OK to """{"id":"s1","fullName":{"ar":"يوسف"},"nationalIdMasked":"**********0023",
                    "guardians":[{"relation":"FATHER","isPrimary":true,"guardian":{"fullName":{"ar":"أحمد"},"phone":"+201012345678"}}],"siblings":[]}"""
                "GET /api/v1/students/s1/id-card" -> HttpStatusCode.OK to png
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = StudentsStore(api, this)
        store.dispatch(StudentsIntent.Load)
        val listed = store.state.first { it.students.isNotEmpty() }
        assertEquals("يوسف", listed.students.single().fullName.ar)
        assertTrue(listed.students.single().hasMedicalAlert)

        store.dispatch(StudentsIntent.Open("s1"))
        val detail = store.state.first { it.selected != null }
        assertEquals("**********0023", detail.selected!!.nationalIdMasked)
        assertEquals("+201012345678", detail.selected.guardians.single().guardian!!.phone)

        store.dispatch(StudentsIntent.ShowCard)
        val withCard = store.state.first { it.card != null }
        assertContentEquals(png, withCard.card)
        val cardCall = requests.last()
        assertEquals("PNG", cardCall.url.parameters["format"])
        assertEquals("Bearer at", cardCall.headers[HttpHeaders.Authorization])

        store.dispatch(StudentsIntent.Close)
        assertNull(store.state.value.selected)
        assertNull(store.state.value.card)
    }

    @Test
    fun searchSendsTheQuery() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val store = StudentsStore(api(requests) { HttpStatusCode.OK to """{"items":[]}""" }, this)
        store.dispatch(StudentsIntent.QueryChanged("منى"))
        store.dispatch(StudentsIntent.Search)
        store.state.first { !it.loading }
        testScheduler.advanceUntilIdle()
        assertEquals("منى", requests.single().url.parameters["q"])
    }

    @Test
    fun aHiddenStudentShowsNotFound() = runTest(StandardTestDispatcher()) {
        val store = StudentsStore(api(mutableListOf()) { HttpStatusCode.NotFound to """{"code":"not-found"}""" }, this)
        store.dispatch(StudentsIntent.Open("other"))
        val state = store.state.first { it.error != null }
        assertEquals("not-found", state.error)
        assertFalse(state.loadingDetail)
    }

    @Test
    fun teacherSeesCurrentClassesAndRoster() = runTest(StandardTestDispatcher()) {
        val api = api(mutableListOf()) { route ->
            when (route) {
                "GET /api/v1/teaching-assignments" -> HttpStatusCode.OK to """[
                    {"id":"a1","subjectName":{"ar":"الرياضيات"},"className":{"ar":"الأول أ"},"validFrom":"2026-09-01"},
                    {"id":"a0","subjectName":{"ar":"العلوم"},"className":{"ar":"الأول ب"},"validFrom":"2026-09-01","validTo":"2026-10-31"}]"""
                "GET /api/v1/teaching-assignments/a1/roster" -> HttpStatusCode.OK to """[{"id":"s1","fullName":{"ar":"يوسف"}},{"id":"s2","fullName":{"ar":"منى"},"hasMedicalAlert":true}]"""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = ClassesStore(api, this)
        store.dispatch(ClassesIntent.Load)
        val loaded = store.state.first { it.assignments.isNotEmpty() }
        // Past assignments (with an end date) are not shown as current classes.
        assertEquals(listOf("a1"), loaded.assignments.map { it.id })

        store.dispatch(ClassesIntent.OpenRoster(loaded.assignments.single()))
        val roster = store.state.first { it.roster.isNotEmpty() }
        assertEquals(listOf("يوسف", "منى"), roster.roster.map { it.fullName.ar })
        store.dispatch(ClassesIntent.Back)
        assertNull(store.state.value.open)
    }

    @Test
    fun permissionMatchingFollowsTheServer() {
        assertTrue(permits(listOf("*"), "people:student:view"))
        assertTrue(permits(listOf("people:*"), "people:student:view"))
        assertTrue(permits(listOf("people:*:view"), "people:student:view"))
        assertFalse(permits(listOf("people:*:view"), "people:student:update"))
        assertFalse(permits(listOf("academic:*"), "people:student:view"))
        assertEquals(Res.string.my_children, studentsTitle("parent"))
        assertEquals(Res.string.students_title, studentsTitle("teacher"))
    }
}
