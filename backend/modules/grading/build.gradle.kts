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
    implementation(project(":modules:finance"))
    implementation(project(":modules:notification"))
    implementation(project(":modules:imports"))
    implementation(project(":modules:assessment"))
    implementation(libs.pdfbox)        // merging a class's report cards into one print
}
