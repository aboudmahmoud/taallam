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
    implementation(project(":modules:attendance"))
    implementation(project(":modules:notification"))
    implementation(project(":modules:documents"))
    implementation(libs.poi.ooxml)
    implementation(libs.pdfbox)
}
