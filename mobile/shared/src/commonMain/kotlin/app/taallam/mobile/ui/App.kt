package app.taallam.mobile.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextOverflow
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.auth.SessionVault
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.analytics.AnalyticsStore
import app.taallam.mobile.feature.attendance.AttendanceStore
import app.taallam.mobile.feature.bus.BusStore
import app.taallam.mobile.feature.canteen.CanteenStore
import app.taallam.mobile.feature.chat.ChatStore
import app.taallam.mobile.feature.chat.StompChatRealtime
import app.taallam.mobile.feature.classes.ClassesStore
import app.taallam.mobile.feature.exams.ExamStore
import app.taallam.mobile.feature.exams.ResultsStore
import app.taallam.mobile.feature.family.ExamPlanStore
import app.taallam.mobile.feature.family.FamilyState
import app.taallam.mobile.feature.family.FamilyStore
import app.taallam.mobile.feature.family.PresenceStore
import app.taallam.mobile.feature.family.WeekStore
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.home.HomeStore
import app.taallam.mobile.feature.homework.HomeworkStore
import app.taallam.mobile.feature.library.LibraryStore
import app.taallam.mobile.feature.login.AppKind
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginStore
import app.taallam.mobile.feature.notifications.NotificationsStore
import app.taallam.mobile.feature.nursery.NurseryStore
import app.taallam.mobile.feature.people.StudentsStore
import app.taallam.mobile.feature.plans.PlansStore
import app.taallam.mobile.feature.tickets.TicketsStore
import app.taallam.mobile.feature.timetable.TimetableStore
import app.taallam.mobile.feature.tutoring.TutoringStore
import app.taallam.mobile.feature.university.UniversityStore
import app.taallam.mobile.offline.LocalStore
import app.taallam.mobile.offline.MemoryLocalStore
import app.taallam.mobile.offline.OpQueue
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.analytics_children_title
import app.taallam.mobile.resources.analytics_title
import app.taallam.mobile.resources.home_title
import app.taallam.mobile.resources.my_card
import app.taallam.mobile.resources.my_children
import app.taallam.mobile.resources.my_classes
import app.taallam.mobile.resources.students_title
import kotlinx.coroutines.CoroutineScope
import kotlinx.datetime.TimeZone
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource
import kotlin.time.Clock

/**
 * Root composable. Layout direction follows the device language (Arabic → RTL), as do the string resources.
 * [deviceName] identifies this device in the user's session list; [brand] is set in an institution's own build, and
 * [kind] in the apps made for students and for parents, which sign in by phone alone. [vault] keeps the session, so
 * the app opens signed in.
 */
@Composable
fun App(
    baseUrl: String, deviceName: String, localStore: LocalStore = remember { MemoryLocalStore() }, brand: Brand? = null,
    kind: AppKind = AppKind.ALL, vault: SessionVault? = null,
) {
    val tokens = remember { TokenStore(vault = vault) }
    val language = { Locale.current.language }
    val api = remember { TaallamApi(baseUrl, tokens, language) }
    val scope = rememberCoroutineScope()
    val signedIn by tokens.signedIn.collectAsState()
    // Offline copies (rosters, timetable, queued attendance) never outlive the session that saved them.
    var wasSignedIn by remember { mutableStateOf(false) }
    LaunchedEffect(signedIn) {
        if (wasSignedIn && !signedIn) localStore.clear()
        wasSignedIn = signedIn
    }

    // The signed-in institution's colour, else the one chosen at sign-in, else the build's.
    var signedInColor by remember { mutableStateOf<String?>(null) }
    var loginColor by remember { mutableStateOf<String?>(null) }
    MaterialTheme(colorScheme = brandScheme(isSystemInDarkTheme(), signedInColor.takeIf { signedIn }, loginColor, brand?.primaryColor)) {
        if (signedIn) {
            SignedIn(baseUrl, api, localStore, language, scope) { signedInColor = it }
        } else {
            Scaffold { padding ->
                Box(Modifier.fillMaxSize().padding(padding), contentAlignment = Alignment.TopCenter) {
                    val store = remember { LoginStore(api, tokens, scope, language, deviceName, brand?.tenantCode, kind) }
                    val state by store.state.collectAsState()
                    LaunchedEffect(store) { store.dispatch(LoginIntent.Start) }
                    LaunchedEffect(state.primaryColor) { loginColor = state.primaryColor }
                    LoginScreen(state, kind, store::dispatch)
                }
            }
        }
    }
}

@Composable
private fun SignedIn(baseUrl: String, api: TaallamApi, localStore: LocalStore, language: () -> String, scope: CoroutineScope, onColor: (String?) -> Unit) {
    val store = remember { HomeStore(api, scope, localStore) }
    var screen by remember { mutableStateOf(Screen.HOME) }
    val home = { screen = Screen.HOME }
    val me = store.state.collectAsState().value.me
    LaunchedEffect(me?.tenant?.primaryColor) { onColor(me?.tenant?.primaryColor) }
    val granted = me?.permissions.orEmpty()
    val context = me?.activeContext
    val zone = me?.tenant?.timeZone ?: "Africa/Cairo"
    val family = remember(me?.user?.id, context?.assignmentId) { me?.let { m -> FamilyStore(api, m, { permits(m.permissions, it) }, scope) } }
    val familyState = family?.state?.collectAsState()?.value ?: FamilyState()
    val subject = familyState.studentId
    OnBack(screen != Screen.HOME, home)

    Scaffold(
        bottomBar = {
            val tabs = me?.let(::bottomScreens).orEmpty()
            // Not during an exam: one wrong touch must not leave it.
            if (tabs.isNotEmpty() && screen != Screen.EXAMS) {
                NavigationBar {
                    NavigationBarItem(screen == Screen.HOME, home, { LineIcon(IconPaths.House, null) }, label = { Text(stringResource(Res.string.home_title), maxLines = 1) })
                    tabs.forEach { t ->
                        NavigationBarItem(
                            screen == t.screen, { screen = t.screen }, { LineIcon(t.icon, null) },
                            label = { Text(stringResource(t.label), maxLines = 1, overflow = TextOverflow.Ellipsis) },
                        )
                    }
                }
            }
        },
    ) { padding ->
        Box(Modifier.fillMaxSize().padding(padding), contentAlignment = Alignment.TopCenter) {
            when (screen) {
                Screen.HOME -> HomeScreen(store, familyState, { family?.dispatch(it) }) { screen = it }
                Screen.STUDENTS -> StudentsScreen(
                    remember { StudentsStore(api, scope) },
                    title = stringResource(studentsTitle(context?.roleKey)),
                    searchable = context?.roleKey !in setOf("parent", "student"),
                    onBack = home,
                )
                Screen.CLASSES -> ClassesScreen(remember { ClassesStore(api, scope) }, stringResource(Res.string.my_classes), home)
                Screen.TIMETABLE -> TimetableScreen(remember { TimetableStore(api, localStore, scope) }, zone, home)
                Screen.ATTENDANCE -> AttendanceScreen(remember { AttendanceStore(api, localStore, OpQueue(localStore, api::pushOps), scope) }, home)
                Screen.NOTIFICATIONS -> NotificationsScreen(remember { NotificationsStore(api, scope) }, zone, home)
                Screen.FEES -> FeesScreen(remember { FeesStore(api, scope) }, home)
                Screen.PLANS -> PlansScreen(remember { PlansStore(api, localStore, OpQueue(localStore, api::pushOps), scope) }, zone, home)
                Screen.LIBRARY -> LibraryScreen(remember { LibraryStore(api, localStore, scope) }, home)
                Screen.HOMEWORK -> HomeworkScreen(remember(subject) { HomeworkStore(api, scope, subject, readOnly = context?.roleKey == "parent") }, zone, home)
                Screen.EXAMS -> ExamsScreen(remember { ExamStore(api, localStore, scope) }, zone, home)
                Screen.CHAT -> {
                    val realtime = remember { StompChatRealtime(baseUrl, api::liveToken, language) }
                    DisposableEffect(realtime) { onDispose { realtime.stop() } }
                    ChatScreen(remember { ChatStore(api, { me?.user?.id }, scope, realtime) }, me?.user?.id, home)
                }
                Screen.ANALYTICS -> AnalyticsScreen(remember { AnalyticsStore(api, { context?.roleKey }, scope, subject = { subject }) }, stringResource(progressTitle(context?.roleKey)), home)
                Screen.TUTORING -> TutoringScreen(remember { TutoringStore(api, { context?.roleKey }, scope) }, zone, home)
                Screen.NURSERY -> {
                    val clock = runCatching { TimeZone.of(zone) }.getOrDefault(TimeZone.UTC)
                    NurseryScreen(remember { NurseryStore(api, scope, Clock.System.now().toLocalDateTime(clock).date) }, permits(granted, "nursery:pickup:manage"), home)
                }
                Screen.UNIVERSITY -> UniversityScreen(remember { UniversityStore(api, { context?.scopeId }, scope) }, zone, home)
                Screen.BUS -> BusScreen(remember { BusStore(api, scope) }, zone, home)
                Screen.CANTEEN -> CanteenScreen(
                    remember { CanteenStore(api, context?.takeIf { it.roleKey == "student" }?.scopeId, scope) },
                    permits(granted, "addons:canteen:configure"), zone,
                    onBack = home,
                )
                Screen.TICKETS -> TicketsScreen(remember { TicketsStore(api, scope) }, me?.user?.id, zone, home)
                Screen.RESULTS -> ResultsScreen(remember(subject) { ResultsStore(api, scope, subject) }, permits(granted, "grading:appeal:create"), home)
                Screen.WEEK -> if (subject != null) WeekScreen(remember(subject) { WeekStore(api, subject, zone, scope) }, zone, home)
                Screen.PRESENCE -> if (subject != null) PresenceScreen(remember(subject) { PresenceStore(api, subject, zone, scope) }, home)
                Screen.EXAM_PLAN -> if (subject != null) ExamPlanScreen(remember(subject) { ExamPlanStore(api, subject, scope) }, zone, home)
            }
        }
    }
}

/** Signed-in screens reachable from home. */
enum class Screen { HOME, STUDENTS, CLASSES, TIMETABLE, ATTENDANCE, NOTIFICATIONS, FEES, PLANS, LIBRARY, HOMEWORK, EXAMS, RESULTS, CHAT, TICKETS, ANALYTICS, TUTORING, NURSERY, UNIVERSITY, BUS, CANTEEN, WEEK, PRESENCE, EXAM_PLAN }

/** Parents see "my children", students "my card", staff "students". */
fun progressTitle(roleKey: String?): StringResource = if (roleKey == "parent") Res.string.analytics_children_title else Res.string.analytics_title

fun studentsTitle(roleKey: String?): StringResource = when (roleKey) {
    "parent" -> Res.string.my_children
    "student" -> Res.string.my_card
    else -> Res.string.students_title
}

/** Same rule as the server's PermissionMatcher: a trailing * matches the rest, a middle * one segment. */
fun permits(granted: List<String>, required: String): Boolean = granted.any { g ->
    if (g == required) return@any true
    // An institution's "*" never covers platform permissions (ADR-0022).
    if (required.startsWith("platform:") && !g.startsWith("platform:")) return@any false
    if (g == "*") return@any true
    val gs = g.split(":")
    val rs = required.split(":")
    for (i in gs.indices) {
        if (gs[i] == "*" && i == gs.lastIndex) return@any rs.size > i
        if (i >= rs.size || (gs[i] != "*" && gs[i] != rs[i])) return@any false
    }
    gs.size == rs.size
}
