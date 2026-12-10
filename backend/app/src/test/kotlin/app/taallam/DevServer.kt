package app.taallam

import app.taallam.platform.RunMode
import app.taallam.testsupport.IntegrationTest
import com.nimbusds.jose.jwk.Curve
import com.nimbusds.jose.jwk.gen.ECKeyGenerator
import io.zonky.test.db.postgres.embedded.EmbeddedPostgres
import org.springframework.boot.runApplication
import java.io.File
import java.net.Socket
import java.nio.file.Path
import java.security.SecureRandom
import java.util.Base64
import java.util.concurrent.TimeUnit

/**
 * Runs the API against an embedded PostgreSQL (no Docker), with the `dev` profile and the demo tenant.
 * Start with `./gradlew :app:devRun`, or `-Pmode=beta` / `-Pmode=production` (ADR-0024). Data lives in backend/app/build/dev-pg and survives restarts.
 */
fun main(args: Array<String>) {
    val mode = RunMode.of(args.firstOrNull() ?: "stage")
    val dataDir = Path.of("build", "dev-pg").toFile().apply { mkdirs() }
    stopLeftover(dataDir)
    val pg = EmbeddedPostgres.builder().setDataDirectory(dataDir).setCleanDataDirectory(false).setPort(54329).start()
    Runtime.getRuntime().addShutdownHook(Thread { pg.close() })
    // Generated once per data directory and reused, because Flyway sets the role password only on first migration.
    val pwFile = dataDir.parentFile.resolve("dev-pg.app-password")
    val appPassword = if (pwFile.exists()) pwFile.readText().trim() else
        Base64.getUrlEncoder().withoutPadding().encodeToString(ByteArray(18).also(SecureRandom()::nextBytes)).also { pwFile.writeText(it) }
    // The field key protects encrypted columns and stored files, so it must also survive restarts.
    val keyFile = dataDir.parentFile.resolve("dev-pg.field-key")
    val fieldKey = if (keyFile.exists()) keyFile.readText().trim() else
        Base64.getEncoder().encodeToString(ByteArray(32).also(SecureRandom()::nextBytes)).also { keyFile.writeText(it) }
    val jwkFile = dataDir.parentFile.resolve("dev-pg.jwk")
    val jwk = if (jwkFile.exists()) jwkFile.readText() else ECKeyGenerator(Curve.P_256).keyID("dev").generate().toJSONString().also { jwkFile.writeText(it) }
    val url = "jdbc:postgresql://localhost:${pg.port}/postgres"
    runApplication<TaallamApplication>(
        "--taallam.mode=$mode",
        "--taallam.demo-data=true",
        "--taallam.security.jwt.jwk=$jwk",
        // There is no SMS provider yet, so production's codes are read in this window.
        "--taallam.notification.sms=log",
        "--spring.profiles.active=dev",
        "--spring.datasource.url=$url",
        "--spring.datasource.username=taallam_app",
        "--spring.datasource.password=$appPassword",
        "--spring.flyway.url=$url",
        "--spring.flyway.user=postgres",
        "--spring.flyway.password=postgres",
        "--spring.flyway.placeholders.app_db_password=$appPassword",
        "--taallam.cors.allowed-origins=http://localhost:*",
        "--taallam.security.field-key=$fieldKey",
        "--taallam.files.root=" + dataDir.parentFile.resolve("dev-files").absolutePath,
        // Printing needs a browser; without one the server still runs and says that printing is unavailable.
        "--taallam.documents.chromium-path=" + (IntegrationTest.CHROMIUM ?: ""),
        // Without its guards the server is not offered to the network around this machine.
        *(if (mode.guarded) emptyArray() else arrayOf("--server.address=127.0.0.1")),
    )
}

/**
 * Ctrl-C on Windows can end this process before its shutdown hook runs, which leaves the embedded database on its port
 * and the next start failing. Only the database of this data directory is stopped, and not while a server still uses it.
 */
private fun stopLeftover(dataDir: File) {
    val pid = dataDir.resolve("postmaster.pid").takeIf { it.exists() }?.useLines { it.firstOrNull()?.trim()?.toLongOrNull() } ?: return
    val process = ProcessHandle.of(pid).orElse(null) ?: return
    // The number may belong to another program by now.
    if (!process.info().command().orElse("").contains("postgres")) return
    val inUse = runCatching { Socket("localhost", 8080).close() }.isSuccess
    check(!inUse) { "The development server is already running on port 8080: stop it first" }
    println("Stopping the embedded database left by an earlier run (process $pid)")
    val all = process.descendants().toList() + process
    all.forEach { it.destroyForcibly() }
    all.forEach { p -> runCatching { p.onExit().get(10, TimeUnit.SECONDS) } }
}
