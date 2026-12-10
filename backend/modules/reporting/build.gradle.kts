plugins {
    id("org.jetbrains.kotlin.plugin.spring")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:identity"))
    implementation(project(":modules:files"))
    implementation(project(":modules:documents"))
    implementation(libs.poi.ooxml)  // XLSX export
}
