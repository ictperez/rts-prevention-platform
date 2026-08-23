package com.rtsprevention.gateway.core

import com.rtsprevention.gateway.core.contract.DeviceState
import com.rtsprevention.gateway.core.contract.NetworkType
import com.rtsprevention.gateway.core.outbound.SendCoordinator
import com.rtsprevention.gateway.core.platform.CarrierMetadata
import com.rtsprevention.gateway.core.support.Fixtures
import kotlin.test.*
import org.junit.jupiter.api.DisplayName

/**
 * Carrier metadata reported in the device heartbeat.
 *
 * These values exist so a physical test result can be attributed to the network
 * it was observed on: stage-1 validation runs on Globe or DITO, stage 2 on the
 * SMART SIM, and a result from one never closes a verification item scoped to
 * the other. They are **diagnostic only** - the last test in this file asserts
 * that the send path cannot see them at all.
 */
@DisplayName("Carrier metadata - diagnostic attribution only")
class CarrierMetadataTest {

    // --- available carrier metadata (the Globe / DITO stage-1 case) ---

    @Test
    fun `a readable operator is reported as name and numeric`() {
        val carrier = CarrierMetadata.of("Globe Telecom", "51502", simReady = true)
        assertEquals("Globe Telecom", carrier.operatorName)
        assertEquals("51502", carrier.operatorNumeric)
        assertFalse(carrier.isUnknown)
        assertEquals("Globe Telecom (51502)", carrier.describe())
    }

    @Test
    fun `a six digit mcc-mnc is accepted`() {
        // An MNC may be two or three digits; both are valid network identities.
        val carrier = CarrierMetadata.of("DITO Telecommunity", "515660", simReady = true)
        assertEquals("DITO Telecommunity", carrier.operatorName)
        assertEquals("515660", carrier.operatorNumeric)
    }

    @Test
    fun `surrounding whitespace and internal runs are normalized, not rejected`() {
        val carrier = CarrierMetadata.of("  Globe   Telecom \n", " 51502 ", simReady = true)
        assertEquals("Globe Telecom", carrier.operatorName)
        assertEquals("51502", carrier.operatorNumeric)
    }

    @Test
    fun `a carrier other than the production one is reported truthfully`() {
        // Stage 1 exists precisely so this happens. The value must survive
        // intact - quietly normalising it toward the expected carrier would be
        // the exact corruption this field is here to prevent.
        val globe = CarrierMetadata.of("Globe Telecom", "51502", simReady = true)
        val smart = CarrierMetadata.of("SMART Prepaid", "51503", simReady = true)
        assertNotEquals(globe, smart)
        assertEquals("SMART Prepaid", smart.operatorName)
    }

    // --- unavailable carrier metadata ---

    @Test
    fun `blank values report unknown rather than an empty string`() {
        val carrier = CarrierMetadata.of("", "", simReady = true)
        assertNull(carrier.operatorName)
        assertNull(carrier.operatorNumeric)
        assertTrue(carrier.isUnknown)
        assertEquals("UNKNOWN", carrier.describe())
    }

    @Test
    fun `null values report unknown`() {
        assertTrue(CarrierMetadata.of(null, null, simReady = true).isUnknown)
    }

    @Test
    fun `a whitespace-only name is not a name`() {
        val carrier = CarrierMetadata.of("   \t  ", "51502", simReady = true)
        assertNull(carrier.operatorName)
        assertEquals("51502", carrier.operatorNumeric)
        assertEquals("unnamed (51502)", carrier.describe())
    }

    @Test
    fun `unknown carrier metadata is not an error state`() {
        // The device is fully operable without it. Nothing downstream may treat
        // absence as a fault, because absence is the expected value on a SIM
        // that exposes no operator name.
        val state = Fixtures.deviceState(carrier = CarrierMetadata.UNKNOWN)
        assertTrue(state.carrier.isUnknown)
        assertTrue(state.simPresent)
    }

    // --- missing SIM ---

    @Test
    fun `no SIM ready reports unknown even when the platform returns stale values`() {
        // Android can return a cached operator after the SIM is pulled. SIM
        // state is authoritative: no SIM means no carrier, whatever the strings
        // still say.
        val carrier = CarrierMetadata.of("Globe Telecom", "51502", simReady = false)
        assertTrue(carrier.isUnknown)
        assertNull(carrier.operatorName)
        assertNull(carrier.operatorNumeric)
    }

    @Test
    fun `a device with no SIM still produces a valid device state`() {
        val state = Fixtures.deviceState(simPresent = false, carrier = CarrierMetadata.UNKNOWN)
        assertFalse(state.simPresent)
        assertTrue(state.carrier.isUnknown)
    }

    // --- malformed / unknown carrier metadata ---

    @Test
    fun `a numeric that is not five or six digits is rejected`() {
        for (bad in listOf("5", "515", "5150", "5155150", "515-02", "5150a", "abcde", " ")) {
            val carrier = CarrierMetadata.of("Globe Telecom", bad, simReady = true)
            assertNull(carrier.operatorNumeric, "numeric '$bad' should have been rejected")
            // The name is judged independently - a bad numeric does not discard
            // knowledge we do have.
            assertEquals("Globe Telecom", carrier.operatorName)
        }
    }

    @Test
    fun `an overlong name is rejected rather than truncated`() {
        // Truncating would fabricate a carrier name no network uses.
        val long = "X".repeat(CarrierMetadata.MAX_NAME_LENGTH + 1)
        val carrier = CarrierMetadata.of(long, "51502", simReady = true)
        assertNull(carrier.operatorName)
        assertEquals("51502", carrier.operatorNumeric)
    }

    @Test
    fun `a name at the length limit is still accepted`() {
        val atLimit = "X".repeat(CarrierMetadata.MAX_NAME_LENGTH)
        assertEquals(atLimit, CarrierMetadata.of(atLimit, null, simReady = true).operatorName)
    }

    @Test
    fun `control characters are stripped and an all-control name is rejected`() {
        // Raw platform strings are untrusted input (CLAUDE.md 19.3).
        val embedded = "Glo\u0002be"
        assertEquals("Globe", CarrierMetadata.of(embedded, null, simReady = true).operatorName)
        val onlyControl = "\u0001\u0002\u0003"
        assertNull(CarrierMetadata.of(onlyControl, null, simReady = true).operatorName)
    }

    @Test
    fun `a name that looks like a phone number is rejected`() {
        // THE CRITICAL ASSERTION for this field: an MSISDN must never reach the
        // cloud through the carrier label. A real operator name carries no long
        // digit run, so a value that does is malformed - and possibly a
        // subscriber number.
        val suspects = listOf("+639000000000", "09000000000", "Globe 6390000000")
        for (suspect in suspects) {
            assertNull(
                CarrierMetadata.of(suspect, "51502", simReady = true).operatorName,
                "'$suspect' contains a long digit run and must not be reported"
            )
        }
        // A short digit run is ordinary and stays.
        assertEquals("Globe 4G", CarrierMetadata.of("Globe 4G", null, simReady = true).operatorName)
    }

    // --- backward compatibility ---

    @Test
    fun `device state defaults to unknown carrier when the field is not supplied`() {
        // An older gateway omits the JSON fields entirely; a newer one that
        // cannot read them sends null. Both must land on the same value, so the
        // cloud needs no special case for either.
        val state = DeviceState(
            simPresent = true,
            simIdentityHash = null,
            simIdentityMatches = true,
            networkType = NetworkType.WIFI,
            networkConnected = true,
            signalStrengthLevel = null,
            batteryLevel = 50,
            batteryCharging = false,
            storageAvailableMb = 100
        )
        assertEquals(CarrierMetadata.UNKNOWN, state.carrier)
        assertTrue(state.carrier.isUnknown)
    }

    // --- diagnostic only ---

    @Test
    fun `the send path cannot see carrier metadata`() {
        // CLAUDE.md 12.4: the router selects on brand, purpose, health and
        // headroom, and has no input representing carrier state. That guarantee
        // is structural - it holds because no send-path component can reach the
        // value, not because the code currently chooses not to look.
        val fieldTypes = SendCoordinator::class.java.declaredFields.map { it.type.name }
        assertFalse(
            fieldTypes.any { it.contains("CarrierMetadata") || it.contains("DeviceState") },
            "SendCoordinator must hold no carrier or device-state field; found: $fieldTypes"
        )
        val paramTypes = SendCoordinator::class.java.declaredConstructors
            .flatMap { it.parameterTypes.toList() }
            .map { it.name }
        assertFalse(
            paramTypes.any { it.contains("CarrierMetadata") || it.contains("DeviceState") },
            "SendCoordinator must not accept carrier or device state; found: $paramTypes"
        )
    }
}
