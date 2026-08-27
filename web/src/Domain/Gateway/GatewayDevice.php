<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * A registered gateway device (DATA_MODEL.md §4.16a, mirroring `DeviceRecord`).
 *
 * **No customer or order data appears here, ever.** This is device and
 * transport state only - the same rule the device itself enforces with
 * `PayloadGuard`, applied from the other end.
 *
 * `registeredMsisdn` and `reportedMsisdn` are separate on purpose: Android
 * cannot reliably read its own number (V10), so the authoritative sender
 * identity is what an operator recorded and confirmed by a test SMS, and the
 * device-reported value is advisory.
 */
final class GatewayDevice
{
    public function __construct(
        public readonly string $deviceId,
        public readonly string $businessId,
        public readonly string $label,
        /** Base64url SPKI of the device's P-256 public key, bound at enrolment. */
        public readonly string $publicKeySpki,
        public DeviceStatus $deviceStatus,
        public readonly string $deviceFingerprint,
        public string $androidVersion,
        public string $appVersion,
        /** A hash. The raw SIM identifier is never transmitted or stored. */
        public readonly string $simIdentityHash,
        /** Authoritative sender number, recorded by an operator - not device-reported. */
        public readonly string $registeredMsisdn,
        public readonly int $createdAtMillis,
        public ?int $lastHeartbeatAtMillis = null,
        /** Carrier attribution (§7.1). Diagnostic only; nothing routes on it. */
        public ?string $lastCarrierName = null,
        public ?string $lastCarrierNumeric = null,
        public ?string $reportedMsisdn = null,
        public int $configVersion = 1,
        public ?string $activatedBy = null,
        public ?int $activatedAtMillis = null,
        public string $suspendedReason = '',
    ) {
    }

    public function isRefused(): bool
    {
        return $this->deviceStatus->isRefused();
    }

    /** An operator activates. Never automatic (DATA_MODEL.md §4.16a). */
    public function activate(string $operator, int $nowMillis): void
    {
        $this->deviceStatus = DeviceStatus::ACTIVE;
        $this->activatedBy = $operator;
        $this->activatedAtMillis = $nowMillis;
    }

    public function suspend(string $reason): void
    {
        $this->deviceStatus = DeviceStatus::SUSPENDED;
        $this->suspendedReason = $reason;
    }

    public function revoke(string $reason): void
    {
        $this->deviceStatus = DeviceStatus::REVOKED;
        $this->suspendedReason = $reason;
    }

    /** Safe to print. Carries no key material and no MSISDN. */
    public function describe(): string
    {
        return sprintf(
            '%s %s (%s, %s)',
            $this->deviceId,
            $this->deviceStatus->value,
            $this->label,
            $this->businessId,
        );
    }
}
