plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.jetbrains.kotlin.plugin.jpa")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:identity"))
    implementation(project(":modules:people"))
    implementation(project(":modules:finance"))
    implementation(project(":modules:notification"))
    implementation(libs.zxing.core)  // check-in codes
}
