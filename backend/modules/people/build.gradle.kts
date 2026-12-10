plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.jetbrains.kotlin.plugin.jpa")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:identity"))
    implementation(project(":modules:academic"))
    implementation(project(":modules:files"))
    implementation(project(":modules:documents"))
    implementation(libs.zxing.core)  // QR codes on ID cards
    implementation(libs.pdfbox)      // printable ID card PDF
}
