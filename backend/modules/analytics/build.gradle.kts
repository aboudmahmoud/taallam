plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.jetbrains.kotlin.plugin.jpa")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:identity"))
    implementation(project(":modules:academic"))
    implementation(project(":modules:people"))
    implementation(project(":modules:curriculum"))
    implementation(project(":modules:attendance"))
    implementation(project(":modules:grading"))
    implementation(project(":modules:notification"))
    implementation(project(":modules:documents"))
    implementation("com.github.ben-manes.caffeine:caffeine")  // short-lived report results; version from the Spring Boot BOM
    implementation(libs.poi.ooxml)  // XLSX export
}
