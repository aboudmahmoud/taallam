plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.jetbrains.kotlin.plugin.jpa")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:files"))
    implementation(project(":modules:academic"))
    implementation(project(":modules:people"))
    implementation(project(":modules:curriculum"))
    implementation(project(":modules:documents"))
    implementation(project(":modules:ai"))
    implementation(libs.poi.ooxml)  // Word import template, DOCX export
    implementation(libs.zxing.core) // QR on bubble sheets
}
