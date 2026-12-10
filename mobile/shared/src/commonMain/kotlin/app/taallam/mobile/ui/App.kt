package app.taallam.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.attendance.AttendanceStore
import app.taallam.mobile.feature.notifications.NotificationsStore
import app.taallam.mobile.feature.timetable.TimetableStore
import app.taallam.mobile.offline.LocalStore
import app.taallam.mobile.offline.MemoryLocalStore
import app.taallam.mobile.offline.OpQueue
import app.taallam.mobile.resources.attendance_title
import app.taallam.mobile.resources.notifications_title
import app.taallam.mobile.resources.timetable_title
import app.taallam.mobile.feature.home.HomeIntent
import app.taallam.mobile.feature.home.HomeStore
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.homework.HomeworkStore
import app.taallam.mobile.feature.exams.ExamStore
import app.taallam.mobile.feature.exams.ResultsStore
import app.taallam.mobile.resources.exams_title
import app.taallam.mobile.resources.results_title
import app.taallam.mobile.feature.library.LibraryStore
import app.taallam.mobile.feature.plans.PlansStore
import app.taallam.mobile.resources.homework_title
import app.taallam.mobile.resources.library_title
import app.taallam.mobile.resources.plans_title
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginState
import app.taallam.mobile.feature.login.LoginStep
import app.taallam.mobile.feature.login.LoginStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.fees_title
import app.taallam.mobile.resources.active_role
import app.taallam.mobile.resources.all_permissions
import app.taallam.mobile.resources.app_name
import app.taallam.mobile.resources.change_tenant
import app.taallam.mobile.resources.code
import app.taallam.mobile.resources.code_sent_to
import app.taallam.mobile.resources.continue_
import app.taallam.mobile.resources.loading
import app.taallam.mobile.resources.login
import app.taallam.mobile.resources.logout
import app.taallam.mobile.resources.method_otp
import app.taallam.mobile.resources.method_password
import app.taallam.mobile.resources.no_role
import app.taallam.mobile.resources.password
import app.taallam.mobile.resources.phone
import app.taallam.mobile.resources.resend
import app.taallam.mobile.resources.send_code
import app.taallam.mobile.resources.sessions
import app.taallam.mobile.resources.sign_in
import app.taallam.mobile.resources.sign_in_title
import app.taallam.mobile.resources.sign_out_device
import app.taallam.mobile.resources.tagline
import app.taallam.mobile.resources.tenant_code
import app.taallam.mobile.resources.tenant_hint
import app.taallam.mobile.resources.this_device
import app.taallam.mobile.resources.totp
import app.taallam.mobile.resources.unknown_device
import app.taallam.mobile.resources.verify
import app.taallam.mobile.resources.welcome
import androidx.compose.ui.text.intl.Locale
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.taallam.mobile.feature.classes.ClassesStore
import app.taallam.mobile.feature.chat.ChatStore
import app.taallam.mobile.feature.chat.StompChatRealtime
import app.taallam.mobile.feature.tickets.TicketsStore
import app.taallam.mobile.feature.analytics.AnalyticsStore
import app.taallam.mobile.feature.tutoring.TutoringStore
import app.taallam.mobile.feature.nursery.NurseryStore
import app.taallam.mobile.feature.university.UniversityStore
import app.taallam.mobile.feature.bus.BusStore
import app.taallam.mobile.feature.canteen.CanteenStore
import app.taallam.mobile.resources.bus_title
import app.taallam.mobile.resources.canteen_title
import app.taallam.mobile.resources.nursery_title
import app.taallam.mobile.resources.university_title
import kotlinx.datetime.TimeZone
import kotlinx.datetime.toLocalDateTime
import kotlin.time.Clock
import app.taallam.mobile.resources.tutoring_title
import app.taallam.mobile.resources.chat_title
import app.taallam.mobile.resources.tickets_title
import app.taallam.mobile.resources.analytics_title
import androidx.compose.runtime.DisposableEffect
import app.taallam.mobile.feature.people.StudentsStore
import app.taallam.mobile.resources.my_card
import app.taallam.mobile.resources.my_children
import app.taallam.mobile.resources.my_classes
import app.taallam.mobile.resources.students_title

/** Codes, phones and passwords are always left-to-right, even inside the Arabic (RTL) layout. */
private val LtrField = TextStyle(textDirection = TextDirection.Ltr)

/**
 * Root composable. Layout direction follows the device language (Arabic → RTL), as do the string resources.
 * [deviceName] identifies this device in the user's session list; [brand] is set in an institution's own build.
 */
@Composable
fun App(baseUrl: String, deviceName: String, localStore: LocalStore = remember { MemoryLocalStore() }, brand: Brand? = null) {
    val tokens = remember { TokenStore() }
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
    MaterialTheme(colorScheme = brandScheme(signedInColor.takeIf { signedIn }, loginColor, brand?.primaryColor)) {
        Scaffold { padding ->
            Box(Modifier.fillMaxSize().padding(padding), contentAlignment = Alignment.TopCenter) {
                if (signedIn) {
                    val store = remember { HomeStore(api, scope) }
                    var screen by remember { mutableStateOf(Screen.HOME) }
                    val me = store.state.collectAsState().value.me
                    LaunchedEffect(me?.tenant?.primaryColor) { signedInColor = me?.tenant?.primaryColor }
                    when (screen) {
                        Screen.HOME -> HomeScreen(store) { screen = it }
                        Screen.STUDENTS -> StudentsScreen(
                            remember { StudentsStore(api, scope) },
                            title = stringResource(studentsTitle(me?.activeContext?.roleKey)),
                            searchable = me?.activeContext?.roleKey !in setOf("parent", "student"),
                        ) { screen = Screen.HOME }
                        Screen.CLASSES -> ClassesScreen(remember { ClassesStore(api, scope) }, stringResource(Res.string.my_classes)) { screen = Screen.HOME }
                        Screen.TIMETABLE -> TimetableScreen(remember { TimetableStore(api, localStore, scope) }) { screen = Screen.HOME }
                        Screen.ATTENDANCE -> AttendanceScreen(remember { AttendanceStore(api, localStore, OpQueue(localStore, api::pushOps), scope) }) { screen = Screen.HOME }
                        Screen.NOTIFICATIONS -> NotificationsScreen(remember { NotificationsStore(api, scope) }) { screen = Screen.HOME }
                        Screen.FEES -> FeesScreen(remember { FeesStore(api, scope) }) { screen = Screen.HOME }
                        Screen.PLANS -> PlansScreen(remember { PlansStore(api, localStore, OpQueue(localStore, api::pushOps), scope) }, me?.tenant?.timeZone ?: "Africa/Cairo") { screen = Screen.HOME }
                        Screen.LIBRARY -> LibraryScreen(remember { LibraryStore(api, localStore, scope) }) { screen = Screen.HOME }
                        Screen.HOMEWORK -> HomeworkScreen(remember { HomeworkStore(api, scope) }) { screen = Screen.HOME }
                        Screen.EXAMS -> ExamsScreen(remember { ExamStore(api, localStore, scope) }) { screen = Screen.HOME }
                        Screen.CHAT -> {
                            val realtime = remember { StompChatRealtime(baseUrl, api::liveToken, language) }
                            DisposableEffect(realtime) { onDispose { realtime.stop() } }
                            ChatScreen(remember { ChatStore(api, { me?.user?.id }, scope, realtime) }, me?.user?.id) { screen = Screen.HOME }
                        }
                        Screen.ANALYTICS -> AnalyticsScreen(remember { AnalyticsStore(api, { me?.activeContext?.roleKey }, scope) }) { screen = Screen.HOME }
                        Screen.TUTORING -> TutoringScreen(remember { TutoringStore(api, { me?.activeContext?.roleKey }, scope) }, me?.tenant?.timeZone ?: "Africa/Cairo") { screen = Screen.HOME }
                        Screen.NURSERY -> {
                            val zone = runCatching { TimeZone.of(me?.tenant?.timeZone ?: "Africa/Cairo") }.getOrDefault(TimeZone.UTC)
                            NurseryScreen(remember { NurseryStore(api, scope, Clock.System.now().toLocalDateTime(zone).date) }, permits(me?.permissions.orEmpty(), "nursery:pickup:manage")) { screen = Screen.HOME }
                        }
                        Screen.UNIVERSITY -> UniversityScreen(remember { UniversityStore(api, { me?.activeContext?.scopeId }, scope) }, me?.tenant?.timeZone ?: "Africa/Cairo") { screen = Screen.HOME }
                        Screen.BUS -> BusScreen(remember { BusStore(api, scope) }, me?.tenant?.timeZone ?: "Africa/Cairo") { screen = Screen.HOME }
                        Screen.CANTEEN -> CanteenScreen(
                            remember { CanteenStore(api, me?.activeContext?.takeIf { it.roleKey == "student" }?.scopeId, scope) },
                            permits(me?.permissions.orEmpty(), "addons:canteen:configure"), me?.tenant?.timeZone ?: "Africa/Cairo",
                        ) { screen = Screen.HOME }
                        Screen.TICKETS -> TicketsScreen(remember { TicketsStore(api, scope) }, me?.user?.id) { screen = Screen.HOME }
                        Screen.RESULTS -> ResultsScreen(remember { ResultsStore(api, scope) }, permits(me?.permissions.orEmpty(), "grading:appeal:create")) { screen = Screen.HOME }
                    }
                } else {
                    val store = remember { LoginStore(api, tokens, scope, language, deviceName, brand?.tenantCode) }
                    val state by store.state.collectAsState()
                    LaunchedEffect(state.primaryColor) { loginColor = state.primaryColor }
                    LoginScreen(state, store::dispatch)
                }
            }
        }
    }
}

@Composable
fun LoginScreen(state: LoginState, dispatch: (LoginIntent) -> Unit) {
    Column(
        Modifier.widthIn(max = 480.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(24.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        if (state.step == LoginStep.TENANT) {
            Text(stringResource(Res.string.app_name), style = MaterialTheme.typography.headlineMedium, modifier = Modifier.fillMaxWidth(), textAlign = TextAlign.Center)
            Text(stringResource(Res.string.tagline), modifier = Modifier.fillMaxWidth(), textAlign = TextAlign.Center)
            if (!state.tenantFixed) OutlinedTextField(
                value = state.tenantCode, onValueChange = { dispatch(LoginIntent.TenantChanged(it)) }, singleLine = true,
                label = { Text(stringResource(Res.string.tenant_code)) }, supportingText = { Text(stringResource(Res.string.tenant_hint)) },
                textStyle = LtrField, modifier = Modifier.fillMaxWidth(),
            )
            Button(onClick = { dispatch(LoginIntent.Continue) }, enabled = !state.busy && state.tenantCode.isNotBlank(), modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(Res.string.continue_))
            }
        } else {
            Text(state.institutionName, style = MaterialTheme.typography.headlineSmall, modifier = Modifier.fillMaxWidth(), textAlign = TextAlign.Center)
            Text(stringResource(Res.string.sign_in_title), modifier = Modifier.fillMaxWidth(), textAlign = TextAlign.Center)
        }

        when (state.step) {
            LoginStep.TENANT -> Unit
            LoginStep.PHONE -> {
                OutlinedTextField(
                    value = state.phone, onValueChange = { dispatch(LoginIntent.PhoneChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.phone)) }, placeholder = { Text("01xxxxxxxxx") }, textStyle = LtrField,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone), modifier = Modifier.fillMaxWidth(),
                )
                Button(onClick = { dispatch(LoginIntent.SendCode) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.send_code)) }
                TextButton(onClick = { dispatch(LoginIntent.UsePassword) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.method_password)) }
            }
            LoginStep.CODE -> {
                Text(stringResource(Res.string.code_sent_to, state.destination))
                OutlinedTextField(
                    value = state.code, onValueChange = { dispatch(LoginIntent.CodeChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.code)) }, textStyle = LtrField,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword), modifier = Modifier.fillMaxWidth(),
                )
                Button(onClick = { dispatch(LoginIntent.Verify) }, enabled = !state.busy && state.code.length == 6, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.verify)) }
                TextButton(onClick = { dispatch(LoginIntent.SendCode) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.resend)) }
            }
            LoginStep.PASSWORD -> {
                OutlinedTextField(
                    value = state.login, onValueChange = { dispatch(LoginIntent.LoginChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.login)) }, textStyle = LtrField, modifier = Modifier.fillMaxWidth(),
                )
                OutlinedTextField(
                    value = state.password, onValueChange = { dispatch(LoginIntent.PasswordChanged(it)) }, singleLine = true,
                    label = { Text(stringResource(Res.string.password)) }, textStyle = LtrField, visualTransformation = PasswordVisualTransformation(),
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password), modifier = Modifier.fillMaxWidth(),
                )
                if (state.totpRequired) {
                    OutlinedTextField(
                        value = state.totpCode, onValueChange = { dispatch(LoginIntent.TotpChanged(it)) }, singleLine = true,
                        label = { Text(stringResource(Res.string.totp)) }, textStyle = LtrField,
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword), modifier = Modifier.fillMaxWidth(),
                    )
                }
                Button(onClick = { dispatch(LoginIntent.SignIn) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.sign_in)) }
                TextButton(onClick = { dispatch(LoginIntent.UsePhone) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.method_otp)) }
            }
        }

        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.busy) CircularProgressIndicator(Modifier.align(Alignment.CenterHorizontally))
        if (state.step != LoginStep.TENANT && !state.tenantFixed) {
            TextButton(onClick = { dispatch(LoginIntent.ChangeTenant) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.change_tenant)) }
        }
    }
}

/** Signed-in screens reachable from home. */
enum class Screen { HOME, STUDENTS, CLASSES, TIMETABLE, ATTENDANCE, NOTIFICATIONS, FEES, PLANS, LIBRARY, HOMEWORK, EXAMS, RESULTS, CHAT, TICKETS, ANALYTICS, TUTORING, NURSERY, UNIVERSITY, BUS, CANTEEN }

/** Parents see "my children", students "my card", staff "students". */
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

@Composable
fun HomeScreen(store: HomeStore, navigate: (Screen) -> Unit = {}) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(HomeIntent.Load) }
    val language = Locale.current.language
    val me = state.me

    Column(
        Modifier.widthIn(max = 720.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp),
    ) {
        if (me == null) {
            state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
                ?: Text(stringResource(Res.string.loading))
            return@Column
        }
        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
            Text(me.tenant.name.resolve(language), style = MaterialTheme.typography.titleMedium)
            OutlinedButton(onClick = { store.dispatch(HomeIntent.Logout) }) { Text(stringResource(Res.string.logout)) }
        }
        Text(stringResource(Res.string.welcome, me.user.displayName), style = MaterialTheme.typography.headlineSmall)
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }

        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(stringResource(Res.string.active_role), style = MaterialTheme.typography.titleSmall)
                val active = me.activeContext
                if (active == null) {
                    Text(stringResource(Res.string.no_role))
                } else {
                    Text(roleText(active.roleKey)?.let { stringResource(it) } ?: active.roleName.resolve(language))
                    if ("*" in me.permissions) Text(stringResource(Res.string.all_permissions), style = MaterialTheme.typography.bodySmall)
                }
            }
        }

        val role = me.activeContext?.roleKey
        if (permits(me.permissions, "people:student:view")) {
            Button(onClick = { navigate(Screen.STUDENTS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(studentsTitle(role))) }
        }
        if (role == "teacher" && permits(me.permissions, "curriculum:assignment:view")) {
            Button(onClick = { navigate(Screen.CLASSES) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.my_classes)) }
        }
        if (role in setOf("teacher", "student") && permits(me.permissions, "scheduling:timetable:view")) {
            Button(onClick = { navigate(Screen.TIMETABLE) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.timetable_title)) }
        }
        if (role == "teacher" && permits(me.permissions, "attendance:record:create")) {
            Button(onClick = { navigate(Screen.ATTENDANCE) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.attendance_title)) }
        }
        if (role in setOf("parent", "student") && permits(me.permissions, "finance:ledger:view")) {
            Button(onClick = { navigate(Screen.FEES) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_title)) }
        }
        if (role == "teacher" && permits(me.permissions, "curriculum:plan:view")) {
            Button(onClick = { navigate(Screen.PLANS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.plans_title)) }
        }
        if (permits(me.permissions, "content:item:view")) {
            Button(onClick = { navigate(Screen.LIBRARY) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.library_title)) }
        }
        if (role == "student" && permits(me.permissions, "homework:item:view")) {
            Button(onClick = { navigate(Screen.HOMEWORK) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.homework_title)) }
        }
        if (role == "student" && permits(me.permissions, "exams:attempt:take")) {
            Button(onClick = { navigate(Screen.EXAMS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.exams_title)) }
        }
        if (role in setOf("parent", "student") && permits(me.permissions, "grading:result:view")) {
            Button(onClick = { navigate(Screen.RESULTS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.results_title)) }
        }
        if (permits(me.permissions, "chat:conversation:view")) {
            Button(onClick = { navigate(Screen.CHAT) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.chat_title)) }
        }
        if (role in setOf("parent", "student", "teacher") && permits(me.permissions, "analytics:dashboard:view")) {
            Button(onClick = { navigate(Screen.ANALYTICS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.analytics_title)) }
        }
        if (role in setOf("parent", "student", "external-learner") && me.features["tutoring"] == true && permits(me.permissions, "tutoring:offering:view")) {
            Button(onClick = { navigate(Screen.TUTORING) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.tutoring_title)) }
        }
        if (role == "parent" && me.features["nursery"] == true && permits(me.permissions, "nursery:daily-report:view")) {
            Button(onClick = { navigate(Screen.NURSERY) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.nursery_title)) }
        }
        if (role == "student" && me.features["university"] == true && permits(me.permissions, "university:registration:view")) {
            Button(onClick = { navigate(Screen.UNIVERSITY) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.university_title)) }
        }
        // Drivers and bus supervisors have roles of the school's own making, so the permission decides, not the role.
        if (me.features["transport"] == true && permits(me.permissions, "addons:transport:view")) {
            Button(onClick = { navigate(Screen.BUS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.bus_title)) }
        }
        if (role in setOf("parent", "student") && me.features["canteen"] == true && permits(me.permissions, "addons:canteen:view")) {
            Button(onClick = { navigate(Screen.CANTEEN) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.canteen_title)) }
        }
        if (permits(me.permissions, "support:ticket:view")) {
            Button(onClick = { navigate(Screen.TICKETS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.tickets_title)) }
        }
        OutlinedButton(onClick = { navigate(Screen.NOTIFICATIONS) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.notifications_title)) }

        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(Res.string.sessions), style = MaterialTheme.typography.titleSmall)
                state.sessions.forEach { s ->
                    Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
                        Text(
                            when {
                                s.current -> stringResource(Res.string.this_device)
                                s.deviceName.isNullOrBlank() -> stringResource(Res.string.unknown_device)
                                else -> s.deviceName
                            },
                            modifier = Modifier.weight(1f),
                        )
                        if (!s.current) {
                            TextButton(onClick = { store.dispatch(HomeIntent.RevokeSession(s.id)) }) { Text(stringResource(Res.string.sign_out_device)) }
                        }
                    }
                }
            }
        }
    }
}
