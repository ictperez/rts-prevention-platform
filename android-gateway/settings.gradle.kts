// RTS Prevention Platform — Android SMS Gateway
//
// Two modules, deliberately separated:
//
//   gateway-core : PURE KOTLIN/JVM. Zero Android dependencies. Holds every
//                  correctness-critical transport decision (dedup, expiry,
//                  retry classification, pacing, normalization, payload
//                  guard). Compiles and tests on any JDK.
//
//   app          : Android. Thin adapters only — Room, SmsManager,
//                  BroadcastReceivers, WorkManager, OkHttp, Keystore, UI.
//                  Requires the Android SDK and the Android Gradle Plugin.
//
// The split is not a build convenience. It is the same rule the platform
// architecture applies everywhere: the logic that must be right lives in pure
// functions with no I/O, so it can be tested exhaustively.

pluginManagement {
    repositories {
        gradlePluginPortal()
        mavenCentral()
        google()
    }
}

dependencyResolutionManagement {
    repositories {
        mavenCentral()
        google()
    }
}

rootProject.name = "rts-android-gateway"

include(":gateway-core")

// The Android module is included only when an Android SDK is present.
// Without it, `./gradlew :gateway-core:test` still runs the full core suite.
val hasAndroidSdk = System.getenv("ANDROID_HOME") != null ||
        System.getenv("ANDROID_SDK_ROOT") != null ||
        file("local.properties").let { it.exists() && it.readText().contains("sdk.dir") }

if (hasAndroidSdk) {
    include(":app")
} else {
    // Say precisely what is missing and how to fix it. Without this, the first
    // symptom a developer meets is "project 'app' not found", which reads like
    // a broken build file rather than a missing SDK.
    logger.lifecycle(
        """
        [rts-gateway] Android SDK not detected - the :app module is excluded from this build.

          :gateway-core still builds and its full test suite still runs:
              ./gradlew :gateway-core:test

          :app (the APK) needs an Android SDK. Either export ANDROID_HOME, or create
          android-gateway/local.properties containing:
              sdk.dir=/absolute/path/to/android-sdk

          Required components: platforms;android-35, build-tools;35.0.0, JDK 17+.
          Full prerequisites: docs/ANDROID_GATEWAY_BUILD_PREREQUISITES.md

          Until then, ':app:assembleDebug' fails with "project 'app' not found" -
          that is this guard, not a build error.
        """.trimIndent()
    )
}
