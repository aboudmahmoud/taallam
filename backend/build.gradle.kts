import org.jetbrains.kotlin.gradle.dsl.JvmTarget
import org.jetbrains.kotlin.gradle.dsl.KotlinJvmProjectExtension

plugins {
    alias(libs.plugins.kotlin.jvm) apply false
    alias(libs.plugins.kotlin.spring) apply false
    alias(libs.plugins.kotlin.jpa) apply false
    alias(libs.plugins.spring.boot) apply false
    alias(libs.plugins.spring.dependency.management) apply false
}

val catalog = extensions.getByType<VersionCatalogsExtension>().named("libs")

subprojects {
    group = "app.taallam"
    version = "0.1.0-SNAPSHOT"

    apply(plugin = "org.jetbrains.kotlin.jvm")

    configure<KotlinJvmProjectExtension> {
        jvmToolchain(21)
        compilerOptions {
            jvmTarget.set(JvmTarget.JVM_21)
            freeCompilerArgs.addAll("-Xjsr305=strict", "-Xannotation-default-target=param-property")
        }
    }

    dependencies {
        "implementation"(platform("org.springframework.boot:spring-boot-dependencies:${catalog.findVersion("spring-boot").get()}"))
        "implementation"(platform(catalog.findLibrary("spring-modulith-bom").get()))
        "testImplementation"(platform("org.springframework.boot:spring-boot-dependencies:${catalog.findVersion("spring-boot").get()}"))
        "testImplementation"("org.junit.jupiter:junit-jupiter")
        "testImplementation"("org.assertj:assertj-core")
        "testImplementation"(catalog.findLibrary("mockk").get())
        "testRuntimeOnly"("org.junit.platform:junit-platform-launcher")
    }

    tasks.withType<Test>().configureEach {
        useJUnitPlatform()
        maxHeapSize = "1g"   // ChatRealtimeIT runs a second application instance in the same JVM
        systemProperty("user.timezone", "Africa/Cairo") // the same day as the server's clock, at any hour; ArchitectureTest keeps the machine's zone out of the code
        // Keeps a JVM crash report next to the build output; mockk attaches its agent at runtime.
        jvmArgs("-XX:ErrorFile=${layout.buildDirectory.get().asFile}/hs_err_pid%p.log", "-XX:+EnableDynamicAgentLoading", "-Xshare:off")
        testLogging { events("failed"); exceptionFormat = org.gradle.api.tasks.testing.logging.TestExceptionFormat.FULL }
    }
}
