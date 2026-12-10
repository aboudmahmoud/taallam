import com.android.build.api.variant.BuildConfigField
import java.util.Properties

plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.compose)
}

/**
 * White-label builds (Q10): every brands/<name>.properties is a product flavour with its own application id, name,
 * institution and colour. An icon or other resources go in src/<name>/res. "taallam" is the platform's own app, which
 * asks for the institution's code. Build one with
 * :androidApp:bundle<Name>AllRelease, or StudentRelease or ParentRelease for its app for students or parents.
 */
val brands = rootDir.resolve("brands").listFiles { f -> f.extension == "properties" }.orEmpty().sortedBy { it.name }.associate { file ->
    val name = file.nameWithoutExtension
    require(Regex("[a-z][a-z0-9]{1,29}").matches(name) && name != "taallam") { "Brand file names are lowercase letters and digits: $name" }
    val p = Properties().apply { file.reader(Charsets.UTF_8).use(::load) }
    fun value(key: String, pattern: String) = p.getProperty(key)?.trim()?.takeIf { Regex(pattern).matches(it) } ?: error("brands/${file.name}: $key is missing or invalid")
    name to mapOf(
        "applicationId" to value("applicationId", "[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+"),
        "appName" to value("appName", ".{1,30}"),
        "tenantCode" to value("tenantCode", "[a-z0-9-]{3,40}"),
        "primaryColor" to value("primaryColor", "#[0-9a-fA-F]{6}"),
    )
}

android {
    namespace = "app.taallam.mobile.android"
    // Compose 1.13 artifacts require API 37.1.
    compileSdk { version = release(37) { minorApiLevel = 1 } }

    defaultConfig {
        applicationId = "app.taallam.mobile"
        minSdk = 26
        targetSdk = 36
        versionCode = providers.environmentVariable("VERSION_CODE").map(String::toInt).getOrElse(1)
        versionName = "0.1.0"
    }
    buildFeatures {
        compose = true
        buildConfig = true
    }
    flavorDimensions += listOf("brand", "audience")
    productFlavors {
        create("taallam") {
            dimension = "brand"
            isDefault = true
            buildConfigField("String", "TENANT_CODE", "null")
            buildConfigField("String", "PRIMARY_COLOR", "null")
        }
        brands.forEach { (name, b) ->
            create(name) {
                dimension = "brand"
                applicationId = b.getValue("applicationId")
                buildConfigField("String", "TENANT_CODE", "\"${b.getValue("tenantCode")}\"")
                buildConfigField("String", "PRIMARY_COLOR", "\"${b.getValue("primaryColor")}\"")
            }
        }
    }
    // Who the app is for (ADR-0025): the student and parent apps sign in by phone alone, with no institution to choose.
    productFlavors {
        create("all") {
            dimension = "audience"
            isDefault = true
        }
        create("student") {
            dimension = "audience"
            applicationIdSuffix = ".student"
        }
        create("parent") {
            dimension = "audience"
            applicationIdSuffix = ".parent"
        }
    }
    // The signing key is given to the build by CI secrets; without it, release bundles are unsigned.
    val keystore = providers.environmentVariable("ANDROID_KEYSTORE_FILE").orNull
    if (keystore != null) {
        signingConfigs.create("release") {
            storeFile = file(keystore)
            storePassword = providers.environmentVariable("ANDROID_KEYSTORE_PASSWORD").get()
            keyAlias = providers.environmentVariable("ANDROID_KEY_ALIAS").get()
            keyPassword = providers.environmentVariable("ANDROID_KEY_PASSWORD").get()
        }
        buildTypes.getByName("release") { signingConfig = signingConfigs.getByName("release") }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_21
        targetCompatibility = JavaVersion.VERSION_21
    }
}

androidComponents {
    onVariants { variant ->
        val flavors = variant.productFlavors.toMap()
        val audience = flavors.getValue("audience")
        variant.buildConfigFields?.put("AUDIENCE", BuildConfigField("String", "\"${audience.uppercase()}\"", null))
        val suffix = when (audience) {
            "student" -> " · الطالب"
            "parent" -> " · ولي الأمر"
            else -> ""
        }
        val own = if (audience == "all") "@string/app_label" else "@string/app_label_$audience"
        variant.manifestPlaceholders.put("appLabel", brands[flavors.getValue("brand")]?.let { it.getValue("appName") + suffix } ?: own)
    }
}

dependencies {
    implementation(project(":shared"))
    implementation(libs.activity.compose)
}
