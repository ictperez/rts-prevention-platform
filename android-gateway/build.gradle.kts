// Versions are pinned in gradle/libs.versions.toml. Nothing in this project
// uses a dynamic version, a version range, or "latest".
//
// THIS FILE DECLARES NO PLUGINS — deliberately, and it must stay that way.
//
// A plugin named in a root `plugins { }` block is resolved and loaded onto the
// root buildscript classpath even with `apply false`; `apply false` suppresses
// application, not loading. Subprojects inherit that classpath, and a
// subproject that then requests the same plugin *with a version* fails with:
//
//     Error resolving plugin [id: '...', version: '...']
//     > the plugin is already on the classpath with an unknown version,
//       so compatibility cannot be checked
//
// Two consequences, both of which this project has actually hit:
//
//   1. Declaring the ANDROID plugins here would make the entire build — and so
//      `:gateway-core:test` — require Google's Maven repository, on machines
//      that have no Android toolchain at all.
//
//   2. Declaring `org.jetbrains.kotlin.jvm` here broke `:app`. The Kotlin JVM
//      and Kotlin Android plugin ids ship in the SAME artifact
//      (org.jetbrains.kotlin:kotlin-gradle-plugin), whose jar carries
//      META-INF/gradle-plugins descriptors for both `org.jetbrains.kotlin.jvm`
//      and `org.jetbrains.kotlin.android`. Loading it here for :gateway-core
//      therefore put the Android plugin on :app's classpath at an unknown
//      version, and :app's own versioned request could no longer be satisfied.
//
// Each module declares the plugins it needs, with the version coming from the
// catalog alias: :gateway-core takes kotlin-jvm, :app takes the Android,
// Kotlin Android, KSP and serialization plugins. Nothing is shared through the
// root, so nothing leaks between the two toolchains.

allprojects {
    group = "com.rtsprevention.gateway"
    version = "0.1.0"
}
