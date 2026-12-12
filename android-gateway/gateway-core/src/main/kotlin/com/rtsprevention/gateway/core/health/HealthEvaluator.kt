package com.rtsprevention.gateway.core.health

import com.rtsprevention.gateway.core.contract.DeviceState
import com.rtsprevention.gateway.core.contract.PermissionState

/** How the gateway is doing, from the device's own point of view. */
enum class LocalHealth { HEALTHY, DEGRADED, UNHEALTHY }

/**
 * One reason the gateway is not fully healthy.
 *
 * [blocking] conditions stop sending. Non-blocking ones are warnings the
 * operator should see before they become blocking.
 */
data class HealthIssue(val code: String, val detail: String, val blocking: Boolean)

data class HealthAssessment(
    val health: LocalHealth,
    val issues: List<HealthIssue>
) {
    /**
     * The single question the diagnostic UI exists to answer.
     *
     * False must be visually unmistakable: an operator glancing at the phone
     * needs to know the gateway is not carrying traffic.
     */
    val safeToOperate: Boolean get() = issues.none { it.blocking }

    val blockingIssues: List<HealthIssue> get() = issues.filter { it.blocking }
}

/**
 * Evaluates device health from reported state.
 *
 * Pure: same inputs, same assessment, no I/O and no clock. The heartbeat
 * builder and the diagnostic UI both use this, so the phone screen and the
 * cloud can never disagree about whether the device is healthy.
 */
object HealthEvaluator {

    fun evaluate(
        state: DeviceState,
        permissions: PermissionState,
        queueDepth: Int,
        queueMax: Int,
        oldestQueuedAgeSeconds: Long,
        consecutiveSendFailures: Int = 0,
        lowBatteryThreshold: Int = 20,
        // Required, with no default, so every caller has to say. A device
        // that has not enrolled carries no traffic in either direction, and
        // the banner must not tell an operator otherwise.
        enrolled: Boolean
    ): HealthAssessment {
        val issues = mutableListOf<HealthIssue>()

        // ---- blocking ----
        if (!enrolled) {
            issues += HealthIssue(
                "NOT_ENROLLED",
                "Not enrolled with the cloud — enter the enrolment code below. " +
                    "Until then nothing is sent and incoming texts are not saved",
                blocking = true
            )
        }
        if (!permissions.smsSend) {
            issues += HealthIssue("SMS_SEND_PERMISSION", "SEND_SMS permission not granted", blocking = true)
        }
        if (!permissions.smsReceive) {
            issues += HealthIssue("SMS_RECEIVE_PERMISSION", "RECEIVE_SMS permission not granted", blocking = true)
        }
        if (!permissions.restrictedSettingsUnlocked) {
            // Android 15+ hard-restricted permissions for sideloaded apps. This
            // can silently reset after an OS update, which is why it is checked
            // on every heartbeat rather than only at first run.
            issues += HealthIssue(
                "RESTRICTED_SETTINGS_LOCKED",
                "Android restricted settings not unlocked — open App info, tap the menu, " +
                    "choose \"Allow restricted settings\", then grant SMS",
                blocking = true
            )
        }
        if (!state.simPresent) {
            issues += HealthIssue("NO_SIM", "No SIM detected", blocking = true)
        }
        if (!state.simIdentityMatches) {
            // The number customers see would have changed, and replies would
            // route to a stranger. Never auto-recovered.
            issues += HealthIssue(
                "SIM_CHANGED",
                "SIM identity differs from the one registered — sending halted pending operator review",
                blocking = true
            )
        }

        // ---- warnings ----
        if (!state.networkConnected) {
            issues += HealthIssue("NO_NETWORK", "No cloud connectivity; queueing locally", blocking = false)
        }
        if (!permissions.notificationsAllowed) {
            issues += HealthIssue(
                "NOTIFICATIONS_BLOCKED",
                "Notification permission not granted — the foreground service notification cannot be shown",
                blocking = false
            )
        }
        if (!permissions.batteryOptimisationExempt) {
            issues += HealthIssue(
                "BATTERY_OPTIMISED",
                "Battery optimisation is active — the OS may suspend the gateway",
                blocking = false
            )
        }
        state.batteryLevel?.let {
            if (it <= lowBatteryThreshold && state.batteryCharging != true) {
                issues += HealthIssue("LOW_BATTERY", "Battery at $it% and not charging", blocking = false)
            }
        }
        if (queueMax > 0 && queueDepth >= queueMax * 0.8) {
            issues += HealthIssue("QUEUE_BACKPRESSURE", "Outbound queue at $queueDepth of $queueMax", blocking = false)
        }
        if (oldestQueuedAgeSeconds > 900) {
            issues += HealthIssue(
                "QUEUE_STALLED",
                "Oldest queued message is ${oldestQueuedAgeSeconds}s old",
                blocking = false
            )
        }
        if (consecutiveSendFailures >= 5) {
            issues += HealthIssue(
                "REPEATED_SEND_FAILURES",
                "$consecutiveSendFailures consecutive send failures — check balance and carrier status",
                blocking = false
            )
        }
        // A null prepaid balance is expected and is NOT an issue: whether the
        // balance can be read at all is unverified (register V9).

        val health = when {
            issues.any { it.blocking } -> LocalHealth.UNHEALTHY
            issues.isNotEmpty() -> LocalHealth.DEGRADED
            else -> LocalHealth.HEALTHY
        }
        return HealthAssessment(health, issues)
    }
}
