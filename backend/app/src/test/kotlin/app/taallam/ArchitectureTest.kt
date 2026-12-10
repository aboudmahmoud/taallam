package app.taallam

import app.taallam.platform.security.RequiresPermission
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.context.annotation.ClassPathScanningCandidateComponentProvider
import org.springframework.core.annotation.AnnotatedElementUtils
import org.springframework.core.type.filter.AnnotationTypeFilter
import org.springframework.modulith.core.ApplicationModules
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RestController

class ArchitectureTest {

    @Test
    fun `modules respect their boundaries`() {
        ApplicationModules.of(TaallamApplication::class.java).verify()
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
