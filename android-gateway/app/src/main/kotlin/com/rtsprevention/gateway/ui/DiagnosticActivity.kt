package com.rtsprevention.gateway.ui

import android.Manifest
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.widget.Toast
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import com.rtsprevention.gateway.BuildConfig
import com.rtsprevention.gateway.GatewayApplication
import com.rtsprevention.gateway.core.util.Redaction
import com.rtsprevention.gateway.databinding.ActivityDiagnosticBinding
import com.rtsprevention.gateway.service.GatewayForegroundService
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * The diagnostic screen.
 *
 * Its single most important job: **make it unmistakable when the gateway is
 * not safe to operate.** A green banner means traffic is flowing; a red one
 * means it is not, and says exactly what a person standing next to the phone
 * must do about it.
 *
 * It shows transport and device state only. **No customer data, no order data,
 * no message bodies, no recipient numbers** — and the device does not hold
 * those anyway. The most a number ever appears as is a mask.
 */
class DiagnosticActivity : AppCompatActivity() {

    private lateinit var binding: ActivityDiagnosticBinding
    private val app: GatewayApplication get() = application as GatewayApplication
    private val timeFormat = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US)

    private val permissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { refresh() }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        binding = ActivityDiagnosticBinding.inflate(layoutInflater)
        setContentView(binding.root)

        binding.buttonGrantPermissions.setOnClickListener { requestPermissions() }
        binding.buttonAppSettings.setOnClickListener { openAppSettings() }
        binding.buttonBatterySettings.setOnClickListener { openBatterySettings() }
        binding.buttonEnrol.setOnClickListener { enrol() }
        binding.buttonRefresh.setOnClickListener { refresh() }
    }

    override fun onResume() { super.onResume(); refresh() }

    private fun refresh() {
        val health = app.currentHealth()
        val permissions = app.platform().permissions()
        val registry = app.deviceRegistry

        // --- the banner ---
        if (health.safeToOperate) {
            binding.bannerStatus.text = "GATEWAY OPERATING"
            binding.bannerStatus.setBackgroundColor(0xFF1B5E20.toInt())
            binding.bannerDetail.text = "Queued: ${app.pendingOutboundCount()}"
        } else {
            binding.bannerStatus.text = "NOT OPERATING — ACTION REQUIRED"
            binding.bannerStatus.setBackgroundColor(0xFFB71C1C.toInt())
            binding.bannerDetail.text = health.blockingIssues.joinToString("\n\n") { "• ${it.detail}" }
        }

        binding.textDeviceId.text = registry.deviceId() ?: "not enrolled"
        binding.textRegistration.text = if (registry.isEnrolled()) {
            "${registry.deviceStatus()} · business ${registry.businessId() ?: "—"}"
        } else "not enrolled"

        binding.textSender.text = Redaction.maskPhone(registry.senderMsisdn())
        binding.textConnection.text = app.platform().networkType().name
        binding.textLastHeartbeat.text = format(app.syncCoordinator.lastHeartbeatAtMillis)
        binding.textLastPull.text = format(app.syncCoordinator.lastSuccessfulPullAtMillis)
        binding.textPendingOutbound.text = app.pendingOutboundCount().toString()
        binding.textLastInbound.text = format(app.lastInboundAtMillis())

        binding.textPermissionSms.text = check(permissions.smsSend && permissions.smsReceive)
        binding.textPermissionNotifications.text = check(permissions.notificationsAllowed)
        binding.textBatteryExempt.text = check(permissions.batteryOptimisationExempt)

        val state = app.platform().deviceState(true, null)
        binding.textSim.text = if (state.simPresent) "present" else "NOT PRESENT"
        binding.textBattery.text = state.batteryLevel?.let {
            "$it%${if (state.batteryCharging == true) " (charging)" else " — NOT CHARGING"}"
        } ?: "unknown"

        binding.textAppVersion.text = "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})"

        // Test-environment stamp. Present so a tester screenshots the carrier,
        // handset, Android build and SIM configuration together with the run —
        // an unattributed result closes nothing, and a Globe observation must
        // never end up filed as a SMART one.
        binding.textCarrier.text = app.platform().carrierLabel()
        binding.textDeviceModel.text = app.platform().deviceLabel()
        binding.textAndroidBuild.text = app.platform().androidLabel()
        binding.textSimConfig.text = app.platform().simConfigLabel()
        binding.textWarnings.text = health.issues
            .filterNot { it.blocking }
            .joinToString("\n") { "• ${it.detail}" }
            .ifBlank { "none" }

        binding.textLog.text = app.logStore.tail(40).joinToString("\n").ifBlank { "no entries" }

        binding.groupEnrolment.visibility =
            if (registry.isEnrolled()) android.view.View.GONE else android.view.View.VISIBLE
    }

    private fun requestPermissions() {
        val wanted = mutableListOf(Manifest.permission.SEND_SMS, Manifest.permission.RECEIVE_SMS)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            wanted += Manifest.permission.POST_NOTIFICATIONS
        }
        permissionLauncher.launch(wanted.toTypedArray())
    }

    /**
     * Android 15+ restricted settings.
     *
     * There is no API to unlock these — it is deliberately a manual user
     * action. All the app can do is take the operator to the right screen and
     * tell them precisely which menu item to tap.
     */
    private fun openAppSettings() {
        Toast.makeText(
            this,
            "Tap the ⋮ menu on this screen, choose \"Allow restricted settings\", then grant SMS",
            Toast.LENGTH_LONG
        ).show()
        startActivity(
            Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName"))
        )
    }

    private fun openBatterySettings() =
        startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS))

    private fun enrol() {
        val code = binding.inputEnrolmentCode.text.toString().trim()
        if (code.isEmpty()) {
            Toast.makeText(this, "Enter the enrolment code from the console", Toast.LENGTH_SHORT).show()
            return
        }
        binding.buttonEnrol.isEnabled = false
        app.backgroundExecutor.execute {
            val ok = app.syncCoordinator.enrol(code)
            runOnUiThread {
                binding.buttonEnrol.isEnabled = true
                Toast.makeText(
                    this,
                    if (ok) "Enrolled. Awaiting operator activation in the console." else "Enrolment failed — check the code and connectivity",
                    Toast.LENGTH_LONG
                ).show()
                if (ok) GatewayForegroundService.start(this)
                refresh()
            }
        }
    }

    private fun check(ok: Boolean) = if (ok) "granted" else "NOT GRANTED"
    private fun format(millis: Long?) = millis?.let { timeFormat.format(Date(it)) } ?: "never"
}
