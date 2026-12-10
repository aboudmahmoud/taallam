plugins {
    id("org.jetbrains.kotlin.plugin.spring")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:files"))
    implementation(libs.jsoup)  // cleans document templates
}
