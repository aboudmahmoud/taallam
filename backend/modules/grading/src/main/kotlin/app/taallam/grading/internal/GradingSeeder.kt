package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.platform.persistence.dbJson
import app.taallam.tenancy.InstitutionSeeder
import org.springframework.stereotype.Component
import tools.jackson.databind.JsonNode
import tools.jackson.module.kotlin.treeToValue
import java.util.UUID

/** Seeds the year-wide grading scheme from a template (R33.1). */
@Component
class GradingSeeder(private val results: ResultService, private val academic: AcademicApi) : InstitutionSeeder {
    override val section = "grading"
    override val order = 20

    override fun seed(part: JsonNode, branchId: UUID) {
        val year = academic.activeYear(branchId) ?: return
        if (results.listSchemes(year.id, null, null).isNotEmpty()) return
        val withYear = dbJson.valueToTree<tools.jackson.databind.node.ObjectNode>(part).put("academicYearId", year.id.toString())
        results.createScheme(dbJson.treeToValue<SchemeDto>(withYear))
    }
}
