import java.io.FileInputStream
import java.util.Properties

plugins {
    id("com.android.application")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
}

// Release signing: android/key.properties (never committed) points to the owner's keystore.
// See docs/release/signing.md. Without it, a release build fails (see the check below) instead of silently using
// debug keys; debug builds do not need it.
val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(FileInputStream(keystorePropertiesFile))
}

android {
    namespace = "com.astrorajnathjha.app"
    // permission_handler_android 13.x needs compile SDK 37 (compile-time only;
    // targetSdk/minSdk below are unchanged).
    compileSdk = maxOf(flutter.compileSdkVersion, 37)
    ndkVersion = flutter.ndkVersion

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    defaultConfig {
        applicationId = "com.astrorajnathjha.app"
        minSdk = maxOf(flutter.minSdkVersion, 24)
        targetSdk = flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    signingConfigs {
        if (keystorePropertiesFile.exists()) {
            create("release") {
                keyAlias = keystoreProperties["keyAlias"] as String
                keyPassword = keystoreProperties["keyPassword"] as String
                storeFile = file(keystoreProperties["storeFile"] as String)
                storePassword = keystoreProperties["storePassword"] as String
            }
        }
    }

    buildTypes {
        release {
            // Null without key.properties; release tasks are then stopped below, debug builds still work.
            signingConfig = signingConfigs.findByName("release")
            isMinifyEnabled = true
            isShrinkResources = true
            // Flutter adds its own rules; these add Razorpay's keep rules.
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
    }
}

// Release builds without key.properties fail instead of producing an unsigned app. Checked once the task graph
// is known, so debug builds, `flutter run` and tests work without the owner's keystore.
val releaseSigningConfigured = keystorePropertiesFile.exists()
gradle.taskGraph.whenReady {
    if (!releaseSigningConfigured && allTasks.any { it.name.contains("Release") }) {
        throw GradleException("Release signing is not configured: create android/key.properties (docs/release/signing.md).")
    }
}

kotlin {
    compilerOptions {
        jvmTarget = org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17
    }
}

flutter {
    source = "../.."
}
