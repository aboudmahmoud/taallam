plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.jetbrains.kotlin.plugin.jpa")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:academic"))
    implementation(project(":modules:people"))
    implementation(project(":modules:curriculum"))
    implementation(project(":modules:scheduling"))
    implementation(project(":modules:notification"))
}
