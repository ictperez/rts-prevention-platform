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
import com.rtsprevention.gateway.work.GatewayWork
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

    /**
     * Repaints the screen.
     *
     * **Every read happens off the main thread.** Several of these values come
     * from Room - queue depth, health, last inbound - and Room refuses a query
     * on the main thread, correctly: a UI that blocks on a database is a UI
     * that freezes when the database is busy. The first build on a real device
     * crashed here for exactly that reason.
     *
     * So: collect on the background executor, render on the main thread. The
     * split also means adding a new field to this screen cannot reintroduce the
     * crash, whether or not the new value touches storage.
     */
    private fun refresh() {
        app.backgroundExecutor.execute {
            val snapshot = collectSnapshot()
            runOnUiThread {
                if (!isFinishing && !isDestroyed) render(snapshot)
            }
        }
    }

    /**
     * Everything the screen shows, already formatted. Runs on the background
     * executor - it must touch no view.
     *
     * `timeFormat` is a [SimpleDateFormat] and therefore not thread-safe; it is
     * used only from here, and the executor is single-threaded, so there is one
     * user at a time.
     */
    private fun collectSnapshot(): Snapshot {
        val health = app.currentHealth()
        val permissions = app.platform().permissions()
        val registry = app.deviceRegistry
        val state = app.platform().deviceState(true, null)
        val pending = app.pendingOutboundCount()

        return Snapshot(
            safeToOperate = health.safeToOperate,
            bannerDetail = if (health.safeToOperate) {
                "Queued: $pending"
            } else {
                health.blockingIssues.joinToString("\n\n") { "• ${it.detail}" }
            },
            deviceId = registry.deviceId() ?: "not enrolled",
            registration = if (registry.isEnrolled()) {
                "${registry.deviceStatus()} · business ${registry.businessId() ?: "—"}"
            } else "not enrolled",
            sender = Redaction.maskPhone(registry.senderMsisdn()),
            connection = app.platform().networkType().name,
            lastHeartbeat = format(app.syncCoordinator.lastHeartbeatAtMillis),
            lastPull = format(app.syncCoordinator.lastSuccessfulPullAtMillis),
            pendingOutbound = pending.toString(),
            lastInbound = format(app.lastInboundAtMillis()),
            permissionSms = check(permissions.smsSend && permissions.smsReceive),
            permissionNotifications = check(permissions.notificationsAllowed),
            batteryExempt = check(permissions.batteryOptimisationExempt),
            sim = if (state.simPresent) "present" else "NOT PRESENT",
            battery = state.batteryLevel?.let {
                "$it%${if (state.batteryCharging == true) " (charging)" else " — NOT CHARGING"}"
            } ?: "unknown",
            appVersion = "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})",
            // Test-environment stamp. Present so a tester screenshots the
            // carrier, handset, Android build and SIM configuration together
            // with the run - an unattributed result closes nothing, and a Globe
            // observation must never end up filed as a SMART one.
            carrier = app.platform().carrierLabel(),
            deviceModel = app.platform().deviceLabel(),
            androidBuild = app.platform().androidLabel(),
            simConfig = app.platform().simConfigLabel(),
            warnings = health.issues
                .filterNot { it.blocking }
                .joinToString("\n") { "• ${it.detail}" }
                .ifBlank { "none" },
            log = app.logStore.tail(40).joinToString("\n").ifBlank { "no entries" },
            enrolled = registry.isEnrolled()
        )
    }

    /** Applies a snapshot to the views. Main thread only; reads nothing. */
    private fun render(s: Snapshot) {
        if (s.safeToOperate) {
            binding.bannerStatus.text = "GATEWAY OPERATING"
            binding.bannerStatus.setBackgroundColor(0xFF1B5E20.toInt())
        } else {
            binding.bannerStatus.text = "NOT OPERATING — ACTION REQUIRED"
            binding.bannerStatus.setBackgroundColor(0xFFB71C1C.toInt())
        }
        binding.bannerDetail.text = s.bannerDetail

        binding.textDeviceId.text = s.deviceId
        binding.textRegistration.text = s.registration
        binding.textSender.text = s.sender
        binding.textConnection.text = s.connection
        binding.textLastHeartbeat.text = s.lastHeartbeat
        binding.textLastPull.text = s.lastPull
        binding.textPendingOutbound.text = s.pendingOutbound
        binding.textLastInbound.text = s.lastInbound

        binding.textPermissionSms.text = s.permissionSms
        binding.textPermissionNotifications.text = s.permissionNotifications
        binding.textBatteryExempt.text = s.batteryExempt

        binding.textSim.text = s.sim
        binding.textBattery.text = s.battery
        binding.textAppVersion.text = s.appVersion

        binding.textCarrier.text = s.carrier
        binding.textDeviceModel.text = s.deviceModel
        binding.textAndroidBuild.text = s.androidBuild
        binding.textSimConfig.text = s.simConfig

        binding.textWarnings.text = s.warnings
        binding.textLog.text = s.log

        binding.groupEnrolment.visibility =
            if (s.enrolled) android.view.View.GONE else android.view.View.VISIBLE
    }

    /** One repaint's worth of state, formatted off the main thread. */
    private data class Snapshot(
        val safeToOperate: Boolean,
        val bannerDetail: String,
        val deviceId: String,
        val registration: String,
        val sender: String,
        val connection: String,
        val lastHeartbeat: String,
        val lastPull: String,
        val pendingOutbound: String,
        val lastInbound: String,
        val permissionSms: String,
        val permissionNotifications: String,
        val batteryExempt: String,
        val sim: String,
        val battery: String,
        val appVersion: String,
        val carrier: String,
        val deviceModel: String,
        val androidBuild: String,
        val simConfig: String,
        val warnings: String,
        val log: String,
        val enrolled: Boolean
    )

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
                if (ok) {
                    GatewayForegroundService.start(this)
                    // The heartbeat is what tells the cloud this device exists and
                    // what brings back its ACTIVE status. Without scheduling it here,
                    // a freshly enrolled device stayed "never seen" until the app
                    // process restarted (found on the first live enrolment, 0.2.0).
                    GatewayWork.scheduleAll(this, app.config().heartbeatIntervalSeconds.toLong())
                }
                refresh()
            }
        }
    }

    private fun check(ok: Boolean) = if (ok) "granted" else "NOT GRANTED"
    private fun format(millis: Long?) = millis?.let { timeFormat.format(Date(it)) } ?: "never"
}
