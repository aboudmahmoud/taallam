package app.taallam.platform.web

import app.taallam.platform.security.FeatureFlags
import app.taallam.platform.security.PermissionInterceptor
import org.springframework.beans.factory.ObjectProvider
import org.springframework.context.annotation.Configuration
import org.springframework.web.servlet.config.annotation.InterceptorRegistry
import org.springframework.web.servlet.config.annotation.WebMvcConfigurer

@Configuration(proxyBeanMethods = false)
class WebConfig(private val featureFlags: ObjectProvider<FeatureFlags>) : WebMvcConfigurer {
    override fun addInterceptors(registry: InterceptorRegistry) {
        registry.addInterceptor(PermissionInterceptor(featureFlags.ifAvailable)).addPathPatterns("/api/**")
    }
}

/** Cursor page used by list endpoints. */
data class Page<T>(val items: List<T>, val nextCursor: String?)
