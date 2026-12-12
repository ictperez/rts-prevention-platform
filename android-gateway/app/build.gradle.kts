// Android transport gateway.
//
// Requires the Android SDK and the Android Gradle Plugin. This module is
// excluded from the build when no SDK is present (see settings.gradle.kts), so
// `:gateway-core:test` still runs everywhere.
//
// All correctness-critical logic lives in :gateway-core and is unit-tested
// there. Everything here is an adapter: Room, SmsManager, BroadcastReceivers,
// WorkManager, OkHttp, Keystore, UI.
//
// Every version comes from gradle/libs.versions.toml. No dynamic versions.

plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.android)
    alias(libs.plugins.ksp)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "com.rtsprevention.gateway"
    compileSdk = libs.versions.compileSdk.get().toInt()
    buildToolsVersion = libs.versions.buildTools.get()

    defaultConfig {
        applicationId = "com.rtsprevention.gateway"
        minSdk = libs.versions.minSdk.get().toInt()
        targetSdk = libs.versions.targetSdk.get().toInt()
        versionCode = 2
        versionName = "0.2.0"
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
    }

    buildTypes {
        debug {
            // There is deliberately NO cleartext-permitting variant. TLS
            // validation is never disabled in any build — see the security
            // model and network_security_config.xml.
            isMinifyEnabled = false
            buildConfigField("boolean", "PIN_CERTIFICATES", "false")
        }
        release {
            isMinifyEnabled = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            buildConfigField("boolean", "PIN_CERTIFICATES", "true")
        }
    }

    buildFeatures {
        buildConfig = true
        viewBinding = true
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    kotlinOptions { jvmTarget = libs.versions.javaTarget.get() }

    packaging { resources.excludes += "/META-INF/{AL2.0,LGPL2.1}" }

    // Room schema export, so a schema change is visible in review rather than
    // discovered when a device fails to migrate.
    ksp { arg("room.schemaLocation", "$projectDir/schemas") }
}

dependencies {
    implementation(project(":gateway-core"))

    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.appcompat)
    implementation(libs.google.material)
    implementation(libs.androidx.constraintlayout)
    implementation(libs.androidx.lifecycle.runtime)
    implementation(libs.androidx.lifecycle.service)

    // Persistent queue + dedup ledger.
    implementation(libs.androidx.room.runtime)
    implementation(libs.androidx.room.ktx)
    ksp(libs.androidx.room.compiler)

    // Durable background work.
    implementation(libs.androidx.work.runtime)

    // Cloud transport. OkHttp chosen partly because certificate pinning is
    // first-class in it.
    implementation(libs.squareup.okhttp)
    implementation(libs.kotlinx.serialization.json)

    // Credentials at rest.
    implementation(libs.androidx.security.crypto)

    // DELIBERATELY ABSENT: Firebase Analytics, Crashlytics, or any third-party
    // telemetry. This device handles customer PII; nothing here reports to a
    // third party. FCM may be added later as an optional wake hint ONLY, and
    // never as the sole path for receiving work.

    testImplementation(kotlin("test"))
    testImplementation(libs.robolectric)
    androidTestImplementation(libs.androidx.test.junit)
    androidTestImplementation(libs.androidx.test.runner)
}
