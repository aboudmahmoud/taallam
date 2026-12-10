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
    implementation(project(":modules:scheduling"))
    implementation(project(":modules:finance"))
    implementation(project(":modules:files"))
    implementation(project(":modules:notification"))
    implementation(project(":modules:documents"))
    implementation(project(":modules:booking"))
    implementation(libs.zxing.core) // QR on certificates
    implementation(libs.poi.ooxml) // form responses as XLSX
}
