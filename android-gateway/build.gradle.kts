// Versions are pinned in gradle/libs.versions.toml. Nothing in this project
// uses a dynamic version, a version range, or "latest".
//
// The Android plugins are deliberately NOT declared here, not even with
// `apply false`: Gradle resolves a root-declared plugin regardless, which
// would make the whole build require the Google Maven repository. Declaring
// them only in :app — a module that is itself included only when an Android
// SDK is present — keeps `:gateway-core:test` runnable on a machine with no
// Android toolchain at all.
plugins {
    alias(libs.plugins.kotlin.jvm) apply false
}

allprojects {
    group = "com.rtsprevention.gateway"
    version = "0.1.0"
}
