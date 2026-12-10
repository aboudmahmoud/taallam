plugins {
    id("org.jetbrains.kotlin.plugin.spring")
    id("org.springframework.boot")
}

dependencies {
    implementation(project(":platform-libs:platform-core"))
    implementation(project(":modules:tenancy"))
    implementation(project(":modules:identity"))
    implementation(project(":modules:audit"))
    implementation(project(":modules:files"))
    implementation(project(":modules:academic"))
    implementation(project(":modules:people"))
    implementation(project(":modules:curriculum"))
    implementation(project(":modules:imports"))
    implementation(project(":modules:notification"))
    implementation(project(":modules:scheduling"))
    implementation(project(":modules:attendance"))
    implementation(project(":modules:finance"))
    implementation(project(":modules:content"))
    implementation(project(":modules:documents"))
    implementation(project(":modules:assessment"))
    implementation(project(":modules:grading"))
    implementation(project(":modules:communication"))
    implementation(project(":modules:support"))
    implementation(project(":modules:analytics"))
    implementation(project(":modules:booking"))
    implementation(project(":modules:backoffice"))
    implementation(project(":modules:nursery"))
    implementation(project(":modules:university"))
    implementation(project(":modules:addons"))
    implementation(project(":modules:ai"))
    implementation(project(":modules:reporting"))
    testImplementation(libs.poi.ooxml)
    testImplementation(libs.zxing.core)
    testImplementation(libs.pdfbox)

    testImplementation("org.springframework.boot:spring-boot-starter-test")
    testImplementation("org.springframework.boot:spring-boot-starter-webmvc-test")
    testImplementation("org.springframework.modulith:spring-modulith-starter-test")
    testImplementation(libs.archunit)
    testImplementation("org.springframework.boot:spring-boot-starter-websocket")   // STOMP client in ChatRealtimeIT
    testImplementation(libs.embedded.postgres)
    testImplementation(platform(libs.embedded.postgres.binaries.bom))
    testRuntimeOnly("io.zonky.test.postgres:embedded-postgres-binaries-windows-amd64")
    testRuntimeOnly("io.zonky.test.postgres:embedded-postgres-binaries-linux-amd64")
    testRuntimeOnly("io.zonky.test.postgres:embedded-postgres-binaries-darwin-arm64v8")
}

tasks.bootJar {
    archiveFileName.set("taallam-api.jar")
}

/** Development server on an embedded PostgreSQL: ./gradlew :app:devRun (API on http://localhost:8080), -Pmode=stage|beta|production. */
tasks.register<JavaExec>("devRun") {
    group = "application"
    description = "Runs the API with an embedded PostgreSQL and the demo tenant"
    classpath = sourceSets["test"].runtimeClasspath
    mainClass.set("app.taallam.DevServerKt")
    workingDir = projectDir
    args(providers.gradleProperty("mode").getOrElse("stage"))
}
