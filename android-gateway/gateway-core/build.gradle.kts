import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    kotlin("jvm")
}

// Target JVM 17 bytecode (Android-compatible) while compiling with whatever
// JDK is present. No toolchain download is required, so the module builds in
// a minimal CI container.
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
    // rule be unit-tested on a plain JVM.
    testImplementation(kotlin("test"))
    testImplementation("org.junit.jupiter:junit-jupiter:5.11.3")
    testRuntimeOnly("org.junit.platform:junit-platform-launcher")
}

tasks.test {
    useJUnitPlatform()
    testLogging {
        events("passed", "skipped", "failed")
        showStandardStreams = false
    }
}
