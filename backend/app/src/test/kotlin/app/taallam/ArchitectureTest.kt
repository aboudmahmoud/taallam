package app.taallam

import app.taallam.platform.security.RequiresPermission
import com.tngtech.archunit.core.importer.ClassFileImporter
import com.tngtech.archunit.core.importer.ImportOption
import com.tngtech.archunit.lang.syntax.ArchRuleDefinition.noClasses
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.context.annotation.ClassPathScanningCandidateComponentProvider
import org.springframework.core.annotation.AnnotatedElementUtils
import org.springframework.core.type.filter.AnnotationTypeFilter
import org.springframework.modulith.core.ApplicationModules
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import java.io.File
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.LocalTime
import java.time.ZoneId

class ArchitectureTest {

    @Test
    fun `modules respect their boundaries`() {
        ApplicationModules.of(TaallamApplication::class.java).verify()
    }

    /** "Today" comes from the injected clock: the machine's zone once made a role given after midnight invalid until the morning. */
    @Test
    fun `no code asks the machine what day it is`() {
        val ours = ClassFileImporter().withImportOption(ImportOption.DoNotIncludeTests()).importPackages("app.taallam")
        assertThat(ours).isNotEmpty
        noClasses().should().callMethod(LocalDate::class.java, "now")
            .orShould().callMethod(LocalDateTime::class.java, "now")
            .orShould().callMethod(LocalTime::class.java, "now")
            .orShould().callMethod(ZoneId::class.java, "systemDefault").check(ours)
    }

    /** A notification without a template fails where it is sent, and takes the work around it along. */
    @Test
    fun `every notification has its Arabic and English text`() {
        val templates = JsonMapper().readTree(javaClass.getResourceAsStream("/notification/default-templates.json")).values()
            .filter { it.get("channel").asString() == "IN_APP" }.groupBy({ it.get("eventKey").asString() }, { it.get("locale").asString() })
        val keys = File("../modules").walkTopDown().onEnter { it.name != "build" && it.name != "test" }.filter { it.extension == "kt" }
            .flatMap { f -> Regex(""""([a-z]+\.[a-z-]+)",\s*(?:NotificationCategory|category)""").findAll(f.readText()).map { it.groupValues[1] } }.toSet()
        assertThat(keys).contains("analytics.early-warning", "content.homework-assigned")
        assertThat(keys.filter { templates[it]?.toSet() != setOf("ar", "en") }).isEmpty()
    }

    @Test
    fun `every endpoint declares a permission`() {
        val scanner = ClassPathScanningCandidateComponentProvider(false).apply { addIncludeFilter(AnnotationTypeFilter(RestController::class.java)) }
        val controllers = scanner.findCandidateComponents("app.taallam").map { Class.forName(it.beanClassName) }
        assertThat(controllers).isNotEmpty
        val missing = controllers.flatMap { c ->
            c.declaredMethods
                .filter { AnnotatedElementUtils.hasAnnotation(it, RequestMapping::class.java) }
                .filter { !it.isAnnotationPresent(RequiresPermission::class.java) }
                .map { "${c.simpleName}.${it.name}" }
        }
        assertThat(missing).isEmpty()
    }
}
