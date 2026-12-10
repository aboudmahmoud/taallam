package app.taallam.academic.internal

import app.taallam.kernel.LocalizedText
import app.taallam.tenancy.InstitutionSeeder
import org.springframework.stereotype.Component
import tools.jackson.databind.JsonNode
import java.math.BigDecimal
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

private fun JsonNode.text(): LocalizedText = LocalizedText(get("ar").asString(), get("en")?.asString())

/**
 * Seeds the structure, the current academic year with its terms and months, subjects, rooms and classes from a template
 * (R33.1). The year runs from the template's first month and always contains today, so a new institution can start at once.
 */
@Component
class AcademicSeeder(private val academic: AcademicService, private val clock: Clock) : InstitutionSeeder {
    override val section = "academic"
    override val order = 10

    override fun seed(part: JsonNode, branchId: UUID) {
        if (academic.listYears(branchId).isNotEmpty()) return
        val types = academic.replaceNodeTypes(part.get("nodeTypes").values().map { Triple(it.get("key").asString(), it.get("label").text(), it.get("depth").asInt()) })
            .associate { it.key to it.id }

        val subjects = part.get("subjects")?.values()?.map { s ->
            academic.createSubject(
                SubjectInput(
                    s.get("code").asString(), s.get("name").text(), s.get("category")?.asString()?.let(SubjectCategory::valueOf) ?: SubjectCategory.CORE,
                    s.get("creditHours")?.let { BigDecimal(it.asString()) }, null, null,
                ),
            ).id
        }.orEmpty()

        val today = LocalDate.now(clock)
        val firstMonth = part.get("yearStartMonth").asInt()
        val start = LocalDate.of(if (today.monthValue >= firstMonth) today.year else today.year - 1, firstMonth, 1)
        val end = start.plusYears(1).minusDays(1)
        val year = academic.createYear(branchId, LocalizedText("${start.year}/${end.year}", "${start.year}/${end.year}"), start, end)
        val labels = part.get("terms").values().map { it.text() }.toList()
        val monthsPerTerm = 12 / labels.size
        val terms = academic.replaceTerms(
            year.id,
            labels.mapIndexed { i, label ->
                val from = start.plusMonths((i * monthsPerTerm).toLong())
                TermInput(null, label, i + 1, from, if (i == labels.lastIndex) end else from.plusMonths(monthsPerTerm.toLong()).minusDays(1))
            },
        )
        terms.forEach { t ->
            var m = t.startsOn
            while (!m.isAfter(t.endsOn)) {
                academic.createPeriod(year.id, t.id, PeriodKind.MONTH, LocalizedText("شهر ${m.monthValue}", "Month ${m.monthValue}"), m, m.plusMonths(1).minusDays(1))
                m = m.plusMonths(1)
            }
        }

        val classLetters = part.get("classesPerGrade")?.values()?.map { it.asString() }.orEmpty()
        val capacity = part.get("classCapacity")?.asInt()
        val weekly = part.get("weeklyPeriods")?.asInt()
        fun walk(nodes: JsonNode, parent: UUID?) {
            nodes.values().forEachIndexed { i, n ->
                val node = academic.createNode(NodeInput(branchId, parent, types.getValue(n.get("type").asString()), n.get("code").asString(), n.get("name").text(), i))
                val children = n.get("children")
                if (children != null && children.size() > 0) { walk(children, node.id); return@forEachIndexed }
                if (n.get("offersSubjects")?.asBoolean() != false && subjects.isNotEmpty()) academic.setGradeSubjects(node.id, subjects.map { GradeSubjectInput(it, weekly, true) })
                classLetters.forEach { c ->
                    val code = "${node.code}-$c"
                    academic.createClass(ClassInput(node.id, year.id, code, LocalizedText("${node.name.ar} $c", node.name.en?.let { "$it $c" }), capacity, null, null))
                }
            }
        }
        walk(part.get("nodes"), null)
        part.get("rooms")?.values()?.forEach { r ->
            academic.createRoom(branchId, r.get("code").asString(), r.get("name").text(), RoomKind.valueOf(r.get("kind").asString()), r.get("capacity")?.asInt())
        }
        academic.activateYear(year.id)
    }
}
