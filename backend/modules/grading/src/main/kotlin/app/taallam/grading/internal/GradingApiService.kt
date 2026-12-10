package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.grading.GradingApi
import app.taallam.people.PeopleApi
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.util.UUID

@Service
class GradingApiService(private val results: ResultService, private val people: PeopleApi, private val academic: AcademicApi) : GradingApi {
    @Transactional(readOnly = true)
    override fun letters(studentId: UUID, percentBySubject: Map<UUID, Double>): Map<UUID, String> {
        if (percentBySubject.isEmpty()) return emptyMap()
        val cls = people.currentClasses(listOf(studentId))[studentId]?.let(academic::classInfo) ?: return emptyMap()
        return percentBySubject.mapNotNull { (subject, percent) ->
            val rules = results.schemeFor(cls.academicYearId, cls.gradeNodeId, subject)?.rules() ?: return@mapNotNull null
            if (rules.scaleKind != ScaleKind.LETTER && rules.scaleKind != ScaleKind.GPA) return@mapNotNull null
            GradeCalculator.band(rules.bands, GradeCalculator.round(rules, BigDecimal.valueOf(percent)))?.letter?.let { subject to it }
        }.toMap()
    }
}
