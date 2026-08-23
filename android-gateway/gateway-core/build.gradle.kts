import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    alias(libs.plugins.kotlin.jvm)
}

// Targets JVM 17 bytecode (Android-compatible) while compiling with whatever
// JDK is present, so no toolchain download is required in a minimal CI image.
kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
        freeCompilerArgs.add("-Xjvm-default=all")
    }
}

java {
    sourceCompatibility = JavaVersion.VERSION_17
    targetCompatibility = JavaVersion.VERSION_17
}

dependencies {
    // Deliberately dependency-free at runtime.
    //
    // gateway-core must never depend on Android, on a JSON library, or on an
    // HTTP client. Serialization and transport are adapter concerns handled in
    // :app. Keeping this module free of them is what lets every correctness
    // rule be unit-tested on a plain JVM, with no Android SDK present.
    testImplementation(kotlin("test"))
    testImplementation(libs.junit.jupiter)
    testRuntimeOnly(libs.junit.platform.launcher)
}

tasks.test {
    useJUnitPlatform()
    testLogging {
        events("passed", "skipped", "failed")
        showStandardStreams = false
    }
}
