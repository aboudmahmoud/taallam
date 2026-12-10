package app.taallam.platform.security

import app.taallam.platform.context.TaallamContext
import jakarta.servlet.http.HttpServletRequest
import jakarta.servlet.http.HttpServletResponse
import org.springframework.web.method.HandlerMethod
import org.springframework.web.servlet.HandlerInterceptor

/** Enforces [RequiresPermission] and [RequiresFeature] on every controller method. */
class PermissionInterceptor(private val featureFlags: FeatureFlags?) : HandlerInterceptor {
    override fun preHandle(request: HttpServletRequest, response: HttpServletResponse, handler: Any): Boolean {
        if (handler !is HandlerMethod) return true
        val feature = handler.getMethodAnnotation(RequiresFeature::class.java) ?: handler.beanType.getAnnotation(RequiresFeature::class.java)
        if (feature != null && featureFlags != null && !featureFlags.isEnabled(feature.value)) throw FeatureDisabledProblem(feature.value)

        val annotation = handler.getMethodAnnotation(RequiresPermission::class.java)
            ?: throw IllegalStateException("${handler.beanType.simpleName}.${handler.method.name} lacks @RequiresPermission")
        when (annotation.value) {
            RequiresPermission.PUBLIC -> return true
            RequiresPermission.AUTHENTICATED -> {
                if (TaallamContext.current()?.userId == null) throw AccessDeniedProblem(annotation.value)
                return true
            }
            else -> {
                val ctx = TaallamContext.current()
                if (ctx?.userId == null || !PermissionMatcher.anyMatches(ctx.permissions, annotation.value)) {
                    throw AccessDeniedProblem(annotation.value)
                }
                return true
            }
        }
    }
}
