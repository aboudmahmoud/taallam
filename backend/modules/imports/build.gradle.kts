plugins {
    id("org.jetbrains.kotlin.plugin.spring")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:files"))
    implementation(libs.poi.ooxml)  // xlsx reading and template generation
}
