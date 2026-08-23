import org.jetbrains.kotlin.gradle.dsl.JvmTarget

plugins {
    kotlin("jvm") version "2.1.0"
    application
}

group = "com.rtsprevention.cloud"
version = "0.1.0"

kotlin {
    compilerOptions {
        jvmTarget.set(JvmTarget.JVM_17)
    }
}

java {
    sourceCompatibility = JavaVersion.VERSION_17
    targetCompatibility = JavaVersion.VERSION_17
}

dependencies {
    // The device's own contract types. Shared, not duplicated.
    implementation("com.rtsprevention.gateway:gateway-core:0.1.0")

    // JSON only. The HTTP server is the JDK's own (com.sun.net.httpserver) and
    // ECDSA verification is java.security - neither needs a dependency, and a
    // service that authenticates a device is a poor place to carry ones we do
    // not need.
    implementation("org.jetbrains.kotlinx:kotlinx-serialization-json:1.7.3")

    testImplementation(kotlin("test"))
    testImplementation("org.junit.jupiter:junit-jupiter:5.11.3")
    testRuntimeOnly("org.junit.platform:junit-platform-launcher")
}

application {
    mainClass.set("com.rtsprevention.cloud.MainKt")
}

tasks.test {
    useJUnitPlatform()
    testLogging { events("passed", "skipped", "failed") }
}
