package com.rtsprevention.gateway.platform

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.BatteryManager
import android.os.Build
import android.os.PowerManager
import android.telephony.TelephonyManager
import androidx.core.content.ContextCompat
import com.rtsprevention.gateway.core.contract.DeviceState
import com.rtsprevention.gateway.core.contract.NetworkType
import com.rtsprevention.gateway.core.contract.PermissionState
import com.rtsprevention.gateway.core.platform.CarrierMetadata

/**
 * Reads live device state for the heartbeat and the diagnostic screen.
 *
 * Every value here is best-effort. Several are **UNVERIFIED** on real
 * hardware and are reported as unknown rather than guessed:
 *
 *  - prepaid balance is typically only reachable via USSD (V9) — reported as
 *    unavailable, which is a normal state and not an error;
 *  - the device's own MSISDN is unreliable across devices (V10) — the registry
 *    value is authoritative;
 *  - restricted-settings state cannot be queried directly on Android 15+, so it
 *    is inferred from whether the SMS permissions actually hold.
 */
class PlatformState(private val context: Context) {

    fun permissions(): PermissionState {
        val send = granted(Manifest.permission.SEND_SMS)
        val receive = granted(Manifest.permission.RECEIVE_SMS)
        return PermissionState(
            smsSend = send,
            smsReceive = receive,
            // Android exposes no API for "restricted settings unlocked". If the
            // app is sideloaded on Android 15+ and the permissions did not
            // stick, that is the observable symptom — and it can reset silently
            // after an OS update, which is why this is checked every heartbeat.
            restrictedSettingsUnlocked = send && receive,
            batteryOptimisationExempt = isIgnoringBatteryOptimisations(),
            notificationsAllowed = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                granted(Manifest.permission.POST_NOTIFICATIONS)
            } else true
        )
    }

    fun deviceState(simIdentityMatches: Boolean, simIdentityHash: String?): DeviceState {
        val telephony = context.getSystemService(TelephonyManager::class.java)
        return DeviceState(
            simPresent = telephony?.simState == TelephonyManager.SIM_STATE_READY,
            simIdentityHash = simIdentityHash,
            simIdentityMatches = simIdentityMatches,
            networkType = networkType(),
            networkConnected = networkType() != NetworkType.NONE,
            signalStrengthLevel = null, // requires a listener; not needed for MVP health
            batteryLevel = batteryLevel(),
            batteryCharging = isCharging(),
            storageAvailableMb = context.filesDir.usableSpace / (1024 * 1024),
            prepaidBalance = null,
            prepaidBalanceAvailable = false, // V9 unresolved; null is expected, not an error
            carrier = carrierMetadata()
        )
    }

    /**
     * Carrier attribution for the heartbeat — diagnostic metadata only.
     *
     * Reads the two values Android exposes without `READ_PHONE_STATE` and hands
     * them straight to the pure normalizer, which decides what is reportable.
     * No MSISDN is read here or anywhere else in this class.
     */
    fun carrierMetadata(): CarrierMetadata {
        val telephony = context.getSystemService(TelephonyManager::class.java)
            ?: return CarrierMetadata.UNKNOWN
        return CarrierMetadata.of(
            rawName = telephony.simOperatorName,
            rawNumeric = telephony.simOperator,
            simReady = telephony.simState == TelephonyManager.SIM_STATE_READY
        )
    }

    /**
     * A stable, non-identifying SIM discriminator.
     *
     * Deliberately avoids ICCID/IMSI, which need `READ_PHONE_STATE` — a
     * permission this MVP does not request. The operator identity plus SIM
     * state is enough to notice a swap, and only its **hash** is ever stored.
     */
    fun simDiscriminator(): String? {
        val telephony = context.getSystemService(TelephonyManager::class.java) ?: return null
        if (telephony.simState != TelephonyManager.SIM_STATE_READY) return null
        val operator = telephony.simOperator.orEmpty()
        val name = telephony.simOperatorName.orEmpty()
        val country = telephony.simCountryIso.orEmpty()
        val combined = "$operator|$name|$country"
        return combined.takeIf { it.length > 2 }
    }

    fun networkType(): NetworkType {
        val cm = context.getSystemService(ConnectivityManager::class.java) ?: return NetworkType.NONE
        val caps = cm.getNetworkCapabilities(cm.activeNetwork) ?: return NetworkType.NONE
        if (!caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)) return NetworkType.NONE
        return when {
            caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI) -> NetworkType.WIFI
            caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR) -> NetworkType.MOBILE
            else -> NetworkType.NONE
        }
    }

    fun androidVersion(): String = Build.VERSION.RELEASE ?: Build.VERSION.SDK_INT.toString()
    fun fingerprint(): String = "${Build.MANUFACTURER}/${Build.MODEL}/${Build.ID}"

    // ------------------------------------------------------------------
    // Test-environment attribution
    //
    // Physical test results are only evidence if they carry the environment
    // they came from: carrier, handset, Android build, SIM configuration.
    // The tester must not have to reconstruct those from memory — a single
    // screenshot of the diagnostic screen is the stamp.
    //
    // This matters most for carrier attribution. Stage-1 validation may run
    // on a non-SMART SIM (Globe or DITO), and a result from one network says
    // nothing about another. Naming the carrier on screen is what stops a
    // Globe observation from later being read as a SMART one.
    //
    // None of these values needs a permission the gateway does not already
    // hold: the SIM operator name and MCC/MNC are readable without
    // READ_PHONE_STATE, and everything else comes from Build. The device's
    // own MSISDN is deliberately NOT read here (V10) — the registry value is
    // authoritative and is shown masked.
    // ------------------------------------------------------------------

    /**
     * Carrier as the SIM reports it, e.g. `Globe Telecom (51502)`.
     *
     * Shows exactly what the heartbeat reports — the same normalized values, so
     * the screenshot a tester files and the record the cloud holds cannot
     * disagree. Country is appended for the operator's benefit only and is not
     * part of the contract.
     */
    fun carrierLabel(): String {
        val carrier = carrierMetadata()
        if (carrier.isUnknown) return CarrierMetadata.UNKNOWN_LABEL
        val telephony = context.getSystemService(TelephonyManager::class.java)
        val country = telephony?.simCountryIso.orEmpty().uppercase()
        return if (country.isBlank()) carrier.describe() else "${carrier.describe()} · $country"
    }

    /** Handset make, model and build id. */
    fun deviceLabel(): String = "${Build.MANUFACTURER} ${Build.MODEL} · build ${Build.ID}"

    /** Android release, API level and security patch level. */
    fun androidLabel(): String =
        "Android ${androidVersion()} (API ${Build.VERSION.SDK_INT}) · patch ${Build.VERSION.SECURITY_PATCH}"

    /**
     * What the tester needs for the `SIM configuration` field, as far as it can
     * be read without `READ_PHONE_STATE`.
     *
     * Modem count says whether the handset is dual-SIM capable; it does NOT say
     * which slot carries the gateway SIM or whether a second SIM is inserted.
     * The tester records that by inspection — this is a prompt, not an answer.
     */
    fun simConfigLabel(): String {
        val telephony = context.getSystemService(TelephonyManager::class.java)
            ?: return "unknown"
        val modems = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            telephony.activeModemCount
        } else {
            @Suppress("DEPRECATION")
            telephony.phoneCount
        }
        val state = when (telephony.simState) {
            TelephonyManager.SIM_STATE_READY -> "ready"
            TelephonyManager.SIM_STATE_ABSENT -> "absent"
            else -> "state ${telephony.simState}"
        }
        return "$modems modem(s) · SIM $state · record slot and eSIM state by inspection"
    }

    private fun granted(permission: String) =
        ContextCompat.checkSelfPermission(context, permission) == PackageManager.PERMISSION_GRANTED

    private fun isIgnoringBatteryOptimisations(): Boolean =
        context.getSystemService(PowerManager::class.java)
            ?.isIgnoringBatteryOptimizations(context.packageName) ?: false

    private fun batteryLevel(): Int? =
        context.getSystemService(BatteryManager::class.java)
            ?.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY)
            ?.takeIf { it in 0..100 }

    private fun isCharging(): Boolean? =
        context.getSystemService(BatteryManager::class.java)?.isCharging
}
