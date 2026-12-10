package app.taallam.platform.jobs

import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.PermissionMatcher
import app.taallam.platform.security.RequiresPermission
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import java.util.UUID
import java.util.concurrent.Executors

@Configuration(proxyBeanMethods = false)
class JobsConfig {
    @Bean(destroyMethod = "shutdown")
    fun jobExecutor(): java.util.concurrent.ExecutorService = Executors.newVirtualThreadPerTaskExecutor()

    @Bean
    fun jobService(jdbc: JdbcTemplate, tx: TenantTransactions, json: JsonMapper, jobExecutor: java.util.concurrent.ExecutorService) =
        JobService(jdbc, tx, json, jobExecutor)
}

@RestController
class JobsController(private val jobs: JobService) {
    /** A job is visible to the user who started it (results can contain personal data) and to tenant administrators. */
    @GetMapping("/api/v1/jobs/{id}")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun get(@PathVariable id: UUID): JobView {
        val job = jobs.get(id)
        val ctx = TaallamContext.require()
        if (job.createdBy != ctx.userId && !PermissionMatcher.anyMatches(ctx.permissions, "common:job:view-any")) throw NotFoundException("Job", id)
        return job
    }
}
