rootProject.name = "taallam-backend"

pluginManagement {
    repositories {
        gradlePluginPortal()
        mavenCentral()
    }
}

dependencyResolutionManagement {
    repositories {
        mavenCentral()
    }
}

include(
    "platform-libs:shared-kernel",
    "platform-libs:platform-core",
    "modules:tenancy",
    "modules:identity",
    "modules:audit",
    "modules:files",
    "modules:academic",
    "modules:people",
    "modules:curriculum",
    "modules:imports",
    "modules:notification",
    "modules:scheduling",
    "modules:attendance",
    "modules:finance",
    "modules:content",
    "modules:documents",
    "modules:assessment",
    "modules:grading",
    "modules:communication",
    "modules:support",
    "modules:analytics",
    "modules:booking",
    "modules:backoffice",
    "modules:nursery",
    "modules:university",
    "modules:addons",
    "modules:ai",
    "modules:reporting",
    "app",
)
