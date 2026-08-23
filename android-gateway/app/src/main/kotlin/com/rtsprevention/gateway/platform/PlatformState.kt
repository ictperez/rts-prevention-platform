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
            prepaidBalanceAvailable = false // V9 unresolved; null is expected, not an error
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
