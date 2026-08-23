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
    logger.lifecycle(
        "[rts-gateway] Android SDK not detected — :app excluded from this build. " +
        "Core logic still builds and tests. See docs/ANDROID_GATEWAY_IMPLEMENTATION.md."
    )
}
