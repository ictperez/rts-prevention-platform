// RTS Prevention Platform - cloud bootstrap.
//
// A composite build: :gateway-core is consumed directly from the Android
// gateway build rather than copied. The contract types, enums and id rules the
// device uses ARE the ones the server uses - there is no second definition to
// drift.
//
// The Android build excludes its :app module when no Android SDK is present,
// so including it here costs nothing and needs no Android toolchain.
pluginManagement {
    repositories { gradlePluginPortal(); mavenCentral() }
}
dependencyResolutionManagement {
    repositories { mavenCentral() }
}

rootProject.name = "rts-cloud-bootstrap"

includeBuild("../android-gateway")
