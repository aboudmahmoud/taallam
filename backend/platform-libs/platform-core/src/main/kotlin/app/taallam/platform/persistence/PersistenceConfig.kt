package app.taallam.platform.persistence

import org.hibernate.cfg.MultiTenancySettings
import org.springframework.beans.factory.config.BeanPostProcessor
import org.springframework.boot.hibernate.autoconfigure.HibernatePropertiesCustomizer
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import javax.sql.DataSource

@Configuration(proxyBeanMethods = false)
class PersistenceConfig {

    @Bean
    fun tenantResolver(): TenantResolver = TenantResolver()

    @Bean
    fun tenantHibernateCustomizer(resolver: TenantResolver) = HibernatePropertiesCustomizer { props ->
        props[MultiTenancySettings.MULTI_TENANT_IDENTIFIER_RESOLVER] = resolver
    }

    /** Wraps the application DataSource so every connection carries the tenant for RLS. Flyway uses its own credentials. */
    @Bean
    fun tenantDataSourcePostProcessor(): BeanPostProcessor = object : BeanPostProcessor {
        override fun postProcessAfterInitialization(bean: Any, beanName: String): Any =
            if (bean is DataSource && bean !is TenantAwareDataSource && beanName == "dataSource") TenantAwareDataSource(bean) else bean
    }
}
