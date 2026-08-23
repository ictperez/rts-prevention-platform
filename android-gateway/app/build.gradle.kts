// Android transport gateway.
//
// NOTE: this module requires the Android SDK and the Android Gradle Plugin. It
// is excluded from the build when no SDK is present (see settings.gradle.kts),
// so `:gateway-core:test` still runs everywhere.
//
// All correctness-critical logic lives in :gateway-core and is unit-tested
// there. Everything in this module is an adapter: Room, SmsManager,
// BroadcastReceivers, WorkManager, OkHttp, Keystore, UI.

plugins {
    id("com.android.application") version "8.7.3"
    kotlin("android") version "2.1.0"
    id("com.google.devtools.ksp") version "2.1.0-1.0.29"
    kotlin("plugin.serialization") version "2.1.0"
}

android {
    namespace = "com.rtsprevention.gateway"
    compileSdk = 35

    defaultConfig {
        applicationId = "com.rtsprevention.gateway"
        // minSdk 26: the device is ours, so legacy reach has no value, and 26
        // gives modern foreground-service and job-scheduling semantics.
        minSdk = 26
        targetSdk = 35
        versionCode = 1
        versionName = "0.1.0"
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

    kotlinOptions { jvmTarget = "17" }

    packaging { resources.excludes += "/META-INF/{AL2.0,LGPL2.1}" }
}

dependencies {
    implementation(project(":gateway-core"))

    implementation("androidx.core:core-ktx:1.15.0")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("com.google.android.material:material:1.12.0")
    implementation("androidx.constraintlayout:constraintlayout:2.2.0")
    implementation("androidx.lifecycle:lifecycle-runtime-ktx:2.8.7")
    implementation("androidx.lifecycle:lifecycle-service:2.8.7")

    // Persistent queue + dedup ledger.
    implementation("androidx.room:room-runtime:2.6.1")
    implementation("androidx.room:room-ktx:2.6.1")
    ksp("androidx.room:room-compiler:2.6.1")

    // Durable background work.
    implementation("androidx.work:work-runtime-ktx:2.10.0")

    // Cloud transport. OkHttp is chosen partly because certificate pinning is
    // first-class in it.
    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("org.jetbrains.kotlinx:kotlinx-serialization-json:1.7.3")

    // Credentials at rest.
    implementation("androidx.security:security-crypto:1.1.0-alpha06")

    // DELIBERATELY ABSENT: Firebase Analytics, Crashlytics, or any third-party
    // telemetry. This device handles customer PII; nothing here reports to a
    // third party. FCM may be added later as an optional wake hint ONLY, and
    // never as the sole path for receiving work.

    testImplementation(kotlin("test"))
    testImplementation("org.robolectric:robolectric:4.14.1")
    androidTestImplementation("androidx.test.ext:junit:1.2.1")
    androidTestImplementation("androidx.test:runner:1.6.2")
}
