package app.taallam.mobile.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyGridScope
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.Me
import app.taallam.mobile.feature.family.FamilyIntent
import app.taallam.mobile.feature.family.FamilyState
import app.taallam.mobile.feature.home.HomeIntent
import app.taallam.mobile.feature.home.HomeStore
import app.taallam.mobile.resources.*
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource

/** The parts of the home page, in the order they appear. */
enum class HomeGroup { LEARNING, FOLLOW_UP, CONTACT, SERVICES }

data class HomeTile(val screen: Screen, val label: StringResource, val icon: String, val group: HomeGroup)

/** The screens this person may open: their role's permissions decide, and the institution's own choice of features. */
fun homeTiles(me: Me): List<HomeTile> {
    val role = me.activeContext?.roleKey
    val family = role in setOf("parent", "student")
    fun may(permission: String) = permits(me.permissions, permission)
    fun has(feature: String) = me.features[feature] == true
    return buildList {
        fun tile(show: Boolean, screen: Screen, label: StringResource, icon: String, group: HomeGroup) {
            if (show) add(HomeTile(screen, label, icon, group))
        }
        tile(role == "teacher" && may("curriculum:assignment:view"), Screen.CLASSES, Res.string.my_classes, IconPaths.Users, HomeGroup.LEARNING)
        tile(role in setOf("teacher", "student") && may("scheduling:timetable:view"), Screen.TIMETABLE, Res.string.timetable_title, IconPaths.CalendarDays, HomeGroup.LEARNING)
        tile(role == "parent" && may("scheduling:timetable:view"), Screen.WEEK, Res.string.week_title, IconPaths.CalendarDays, HomeGroup.LEARNING)
        tile(role == "teacher" && may("attendance:record:create"), Screen.ATTENDANCE, Res.string.attendance_title, IconPaths.ClipboardCheck, HomeGroup.LEARNING)
        tile(role == "teacher" && may("curriculum:plan:view"), Screen.PLANS, Res.string.plans_title, IconPaths.ListChecks, HomeGroup.LEARNING)
        tile(family && may("homework:item:view"), Screen.HOMEWORK, Res.string.homework_title, IconPaths.NotebookPen, HomeGroup.LEARNING)
        tile(role == "student" && may("exams:attempt:take"), Screen.EXAMS, Res.string.exams_title, IconPaths.MonitorCheck, HomeGroup.LEARNING)
        tile(role == "parent" && may("grading:result:view"), Screen.EXAM_PLAN, Res.string.exam_plan_title, IconPaths.MonitorCheck, HomeGroup.LEARNING)
        tile(may("content:item:view"), Screen.LIBRARY, Res.string.library_title, IconPaths.BookOpen, HomeGroup.LEARNING)
        tile(role == "student" && has("university") && may("university:registration:view"), Screen.UNIVERSITY, Res.string.university_title, IconPaths.Landmark, HomeGroup.LEARNING)
        tile(family && may("grading:result:view"), Screen.RESULTS, Res.string.results_title, IconPaths.Award, HomeGroup.FOLLOW_UP)
        tile((family || role == "teacher") && may("analytics:dashboard:view"), Screen.ANALYTICS, Res.string.analytics_title, IconPaths.TrendingUp, HomeGroup.FOLLOW_UP)
        tile(family && may("attendance:record:view"), Screen.PRESENCE, Res.string.presence_title, IconPaths.ClipboardCheck, HomeGroup.FOLLOW_UP)
        tile(role == "parent" && has("nursery") && may("nursery:daily-report:view"), Screen.NURSERY, Res.string.nursery_title, IconPaths.Baby, HomeGroup.FOLLOW_UP)
        tile(may("people:student:view"), Screen.STUDENTS, studentsTitle(role), if (family) IconPaths.UserRound else IconPaths.GraduationCap, HomeGroup.FOLLOW_UP)
        tile(may("chat:conversation:view"), Screen.CHAT, Res.string.chat_title, IconPaths.MessagesSquare, HomeGroup.CONTACT)
        tile(may("support:ticket:view"), Screen.TICKETS, Res.string.tickets_title, IconPaths.LifeBuoy, HomeGroup.CONTACT)
        tile(true, Screen.NOTIFICATIONS, Res.string.notifications_title, IconPaths.Bell, HomeGroup.CONTACT)
        tile(family && may("finance:ledger:view"), Screen.FEES, Res.string.fees_title, IconPaths.Wallet, HomeGroup.SERVICES)
        tile((family || role == "external-learner") && has("tutoring") && may("tutoring:offering:view"), Screen.TUTORING, Res.string.tutoring_title, IconPaths.Video, HomeGroup.SERVICES)
        // Drivers and bus supervisors have roles of the school's own making, so the permission decides, not the role.
        tile(has("transport") && may("addons:transport:view"), Screen.BUS, Res.string.bus_title, IconPaths.Bus, HomeGroup.SERVICES)
        tile(family && has("canteen") && may("addons:canteen:view"), Screen.CANTEEN, Res.string.canteen_title, IconPaths.UtensilsCrossed, HomeGroup.SERVICES)
    }
}

/** What stays one press away from anywhere, for a student or a parent. */
internal fun bottomScreens(me: Me): List<HomeTile> {
    if (me.activeContext?.roleKey !in setOf("parent", "student")) return emptyList()
    val tiles = homeTiles(me)
    return listOf(Screen.HOMEWORK, Screen.RESULTS, Screen.CHAT, Screen.NOTIFICATIONS).mapNotNull { s -> tiles.firstOrNull { it.screen == s } }
}

@Composable
private fun groupText(g: HomeGroup) = stringResource(
    when (g) {
        HomeGroup.LEARNING -> Res.string.group_learning
        HomeGroup.FOLLOW_UP -> Res.string.group_follow_up
        HomeGroup.CONTACT -> Res.string.group_contact
        HomeGroup.SERVICES -> Res.string.group_services
    },
)

private fun LazyGridScope.wide(key: String, content: @Composable () -> Unit) = item(key, span = { GridItemSpan(maxLineSpan) }) { content() }

@Composable
fun HomeScreen(store: HomeStore, family: FamilyState, onFamily: (FamilyIntent) -> Unit, navigate: (Screen) -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(HomeIntent.Load) }
    val language = Locale.current.language
    val me = state.me
    if (me == null) {
        Column(Modifier.widthIn(max = 480.dp).padding(24.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            val error = state.error
            if (error == null) {
                Text(stringResource(Res.string.loading))
            } else {
                Text(stringResource(errorText(error)), color = MaterialTheme.colorScheme.error)
                Button(onClick = { store.dispatch(HomeIntent.Load) }) { Text(stringResource(Res.string.refresh)) }
                OutlinedButton(onClick = { store.dispatch(HomeIntent.Logout) }) { Text(stringResource(Res.string.logout)) }
            }
        }
        return
    }
    LaunchedEffect(me.activeContext?.assignmentId) { onFamily(FamilyIntent.Load) }
    val tiles = homeTiles(me)

    LazyVerticalGrid(
        GridCells.Adaptive(104.dp), Modifier.widthIn(max = 840.dp).fillMaxWidth(),
        contentPadding = PaddingValues(16.dp), horizontalArrangement = Arrangement.spacedBy(10.dp), verticalArrangement = Arrangement.spacedBy(10.dp),
    ) {
        wide("head") {
            Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                Avatar(me.user.displayName)
                Column(Modifier.weight(1f)) {
                    Text(stringResource(Res.string.welcome, me.user.displayName), style = MaterialTheme.typography.titleLarge, modifier = Modifier.semantics { heading() })
                    val role = me.activeContext?.let { c -> roleText(c.roleKey)?.let { stringResource(it) } ?: c.roleName.resolve(language) }
                    Text(
                        listOfNotNull(me.tenant.name.resolve(language), role).joinToString(" · "),
                        style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
                IconButton(onClick = { navigate(Screen.NOTIFICATIONS) }) { LineIcon(IconPaths.Bell, stringResource(Res.string.notifications_title)) }
            }
        }
        state.error?.let { wide("error") { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) } }
        if (me.activeContext == null) wide("none") { Text(stringResource(Res.string.no_role)) }
        if (family.children.size > 1) {
            wide("children") {
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    family.children.forEach { c ->
                        FilterChip(selected = c.id == family.studentId, onClick = { onFamily(FamilyIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(language)) })
                    }
                }
            }
        }
        if (family.studentId != null) wide("today") { Today(me, family, navigate) }
        HomeGroup.entries.forEach { group ->
            val here = tiles.filter { it.group == group }
            if (here.isNotEmpty()) {
                wide("g$group") {
                    Text(
                        groupText(group), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold,
                        modifier = Modifier.padding(top = 8.dp).semantics { heading() },
                    )
                }
                items(here, key = { it.screen.name }) { Tile(it) { navigate(it.screen) } }
            }
        }
        wide("sessions") { Sessions(store) }
    }
}

@Composable
private fun Tile(tile: HomeTile, onClick: () -> Unit) {
    Card(Modifier.fillMaxWidth().heightIn(min = 104.dp).clickable(role = Role.Button, onClick = onClick)) {
        Column(Modifier.fillMaxWidth().padding(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            LineIcon(tile.icon, null, size = 28.dp, tint = MaterialTheme.colorScheme.primary)
            Text(stringResource(tile.label), style = MaterialTheme.typography.labelLarge)
        }
    }
}

/** The day at a glance: lessons, homework to hand in, presence, the next exam and what is owed. */
@Composable
private fun Today(me: Me, f: FamilyState, navigate: (Screen) -> Unit) {
    val language = Locale.current.language
    val zone = me.tenant.timeZone
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                val child = f.children.firstOrNull { it.id == f.studentId }?.fullName?.resolve(language)
                Text(if (child == null) stringResource(Res.string.today_title) else stringResource(Res.string.today_of, child), Modifier.weight(1f), style = MaterialTheme.typography.titleMedium)
                if (permits(me.permissions, "scheduling:timetable:view")) TextButton(onClick = { navigate(Screen.WEEK) }) { Text(stringResource(Res.string.whole_week)) }
            }
            if (f.today.isEmpty()) Text(stringResource(if (f.loading) Res.string.loading else Res.string.today_free), color = MaterialTheme.colorScheme.onSurfaceVariant)
            f.today.forEach { OccurrenceRow(it, zone, language) }
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                f.homeworkDue?.let { n ->
                    val label = if (f.homeworkLate > 0) stringResource(Res.string.figure_homework_late, f.homeworkLate) else stringResource(Res.string.figure_homework)
                    Figure(n.toString(), label, f.homeworkLate > 0) { navigate(Screen.HOMEWORK) }
                }
                f.attendance?.attendanceRate?.let { Figure(percentText(it), stringResource(Res.string.figure_presence), it < 0.85) { navigate(Screen.PRESENCE) } }
                f.ledger?.takeIf { it.overdue.amountMinor > 0 }?.let { Figure(money(it.overdue), stringResource(Res.string.fees_overdue), true) { navigate(Screen.FEES) } }
                f.nextExam?.let { e ->
                    Figure(e.title?.resolve(language).orEmpty(), stringResource(Res.string.figure_exam, schoolTime(e.windowStart, zone)), false) {
                        navigate(if (me.activeContext?.roleKey == "parent") Screen.EXAM_PLAN else Screen.EXAMS)
                    }
                }
            }
        }
    }
}

@Composable
private fun Figure(value: String, label: String, alert: Boolean, onClick: () -> Unit) {
    val colors = MaterialTheme.colorScheme
    val ink = if (alert) colors.onErrorContainer else colors.onPrimaryContainer
    Surface(onClick = onClick, shape = MaterialTheme.shapes.medium, color = if (alert) colors.errorContainer else colors.primaryContainer) {
        Column(Modifier.padding(horizontal = 14.dp, vertical = 10.dp)) {
            Text(value, style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold, color = ink)
            Text(label, style = MaterialTheme.typography.bodySmall, color = ink)
        }
    }
}

@Composable
private fun Sessions(store: HomeStore) {
    val state by store.state.collectAsState()
    Card(Modifier.fillMaxWidth().padding(top = 8.dp)) {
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
                    if (!s.current) TextButton(onClick = { store.dispatch(HomeIntent.RevokeSession(s.id)) }) { Text(stringResource(Res.string.sign_out_device)) }
                }
            }
            OutlinedButton(onClick = { store.dispatch(HomeIntent.Logout) }, modifier = Modifier.fillMaxWidth()) {
                LineIcon(IconPaths.LogOut, null, Modifier.padding(end = 8.dp), size = 18.dp, mirrored = true)
                Text(stringResource(Res.string.logout))
            }
        }
    }
}
