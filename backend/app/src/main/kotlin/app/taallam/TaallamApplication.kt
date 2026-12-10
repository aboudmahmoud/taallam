package app.taallam

import org.springframework.boot.autoconfigure.SpringBootApplication
import org.springframework.boot.runApplication
import org.springframework.modulith.Modulithic

@SpringBootApplication
@Modulithic(sharedModules = ["kernel", "platform"])
class TaallamApplication

fun main(args: Array<String>) {
    runApplication<TaallamApplication>(*args)
}
