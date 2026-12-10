package app.taallam.files.internal

import app.taallam.files.FileAccessResolver
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.persistence.TenantTransactions
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.ObjectProvider
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import java.nio.file.Path
import java.time.Clock

@Configuration(proxyBeanMethods = false)
class FilesConfig {
    private val log = LoggerFactory.getLogger(javaClass)

    @Bean
    fun fileStorage(@Value("\${taallam.files.root:data/files}") root: String, enc: FieldEncryptor): FileStorage =
        LocalEncryptedFileStorage(Path.of(root).toAbsolutePath().normalize(), enc.streamEncryptor("files"))

    @Bean
    fun filesService(
        repo: FileObjectRepository,
        storage: FileStorage,
        tx: TenantTransactions,
        resolvers: ObjectProvider<FileAccessResolver>,
        enc: FieldEncryptor,
        clock: Clock,
        @Value("\${taallam.files.clamav.host:}") clamHost: String,
        @Value("\${taallam.files.clamav.port:3310}") clamPort: Int,
    ): FilesService {
        val scanner = if (clamHost.isBlank()) {
            log.warn("taallam.files.clamav.host is not set: uploads are type-checked but not virus-scanned (development only)")
            null
        } else ClamAvScanner(clamHost, clamPort)
        return FilesService(repo, storage, scanner, tx, { resolvers.orderedStream().toList() }, enc.derivedKey("file-links"), clock)
    }
}
