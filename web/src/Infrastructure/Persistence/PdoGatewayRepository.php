<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use Rts\Domain\Gateway\AccessToken;
use Rts\Domain\Gateway\AuthNonce;
use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayDevice;
use Rts\Domain\Repository\GatewayRepository;

/**
 * Gateway state in the RTS application's own database.
 *
 * The same `Database`, the same migration mechanism, the same repository
 * pattern as every other table here - **not a second persistence system**. The
 * Kotlin bootstrap kept its own in-memory store because it was a separate
 * process; this is the backend, so gateway state lives with everything else.
 */
final class PdoGatewayRepository implements GatewayRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // --- devices ---

    public function saveDevice(GatewayDevice $d): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO gateway_devices (
                device_id, business_id, label, public_key_spki, device_status,
                device_fingerprint, android_version, app_version, sim_identity_hash,
                registered_msisdn, reported_msisdn, last_heartbeat_at,
                sim_operator_name, sim_operator_numeric, config_version,
                activated_by, activated_at, suspended_reason, created_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(device_id) DO UPDATE SET
                device_status = excluded.device_status,
                android_version = excluded.android_version,
                app_version = excluded.app_version,
                reported_msisdn = excluded.reported_msisdn,
                last_heartbeat_at = excluded.last_heartbeat_at,
                sim_operator_name = excluded.sim_operator_name,
                sim_operator_numeric = excluded.sim_operator_numeric,
                config_version = excluded.config_version,
                activated_by = excluded.activated_by,
                activated_at = excluded.activated_at,
                suspended_reason = excluded.suspended_reason',
        )->execute([
            $d->deviceId,
            $d->businessId,
            $d->label,
            $d->publicKeySpki,
            $d->deviceStatus->value,
            $d->deviceFingerprint,
            $d->androidVersion,
            $d->appVersion,
            $d->simIdentityHash,
            $d->registeredMsisdn,
            $d->reportedMsisdn,
            $d->lastHeartbeatAtMillis,
            $d->lastCarrierName,
            $d->lastCarrierNumeric,
            $d->configVersion,
            $d->activatedBy,
            $d->activatedAtMillis,
            $d->suspendedReason,
            $d->createdAtMillis,
        ]);
    }

    public function findDevice(string $deviceId): ?GatewayDevice
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_devices WHERE device_id = ?');
        $stmt->execute([$deviceId]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrateDevice($row);
    }

    public function devices(int $limit = 200): array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_devices ORDER BY created_at ASC LIMIT ?');
        $stmt->execute([$limit]);

        return array_map($this->hydrateDevice(...), $stmt->fetchAll());
    }

    // --- enrolment codes ---

    public function saveEnrolmentCode(EnrolmentCode $c): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO gateway_enrolment_codes (
                code_hash, business_id, label, registered_msisdn, issued_at,
                expires_at, used_at, used_by_device_id
             ) VALUES (?,?,?,?,?,?,?,?)
             ON CONFLICT(code_hash) DO UPDATE SET
                used_at = excluded.used_at,
                used_by_device_id = excluded.used_by_device_id',
        )->execute([
            $c->codeHash,
            $c->businessId,
            $c->label,
            $c->registeredMsisdn,
            $c->issuedAtMillis,
            $c->expiresAtMillis,
            $c->usedAtMillis,
            $c->usedByDeviceId,
        ]);
    }

    public function findEnrolmentCode(string $codeHash): ?EnrolmentCode
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_enrolment_codes WHERE code_hash = ?');
        $stmt->execute([$codeHash]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrateCode($row);
    }

    public function redeemCode(string $codeHash, int $nowMillis, callable $buildDevice): ?GatewayDevice
    {
        // A transaction, and the UPDATE carries its own used_at IS NULL guard.
        // Two devices racing on one code must produce one device: the second
        // UPDATE matches no row and the whole redemption is rolled back.
        $this->db->pdo->beginTransaction();

        try {
            $code = $this->findEnrolmentCode($codeHash);
            if ($code === null || !$code->isRedeemable($nowMillis)) {
                $this->db->pdo->rollBack();

                return null;
            }

            $device = $buildDevice($code);

            $claim = $this->db->pdo->prepare(
                'UPDATE gateway_enrolment_codes SET used_at = ?, used_by_device_id = ?
                 WHERE code_hash = ? AND used_at IS NULL',
            );
            $claim->execute([$nowMillis, $device->deviceId, $codeHash]);

            if ($claim->rowCount() !== 1) {
                $this->db->pdo->rollBack();

                return null;
            }

            $this->saveDevice($device);
            $this->db->pdo->commit();

            return $device;
        } catch (\Throwable $e) {
            $this->db->pdo->rollBack();

            throw $e;
        }
    }

    // --- nonces ---

    public function saveNonce(AuthNonce $n): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO gateway_auth_nonces (nonce, device_id, issued_at, expires_at, consumed_at)
             VALUES (?,?,?,?,?)
             ON CONFLICT(nonce) DO UPDATE SET consumed_at = excluded.consumed_at',
        )->execute([$n->nonce, $n->deviceId, $n->issuedAtMillis, $n->expiresAtMillis, $n->consumedAtMillis]);
    }

    public function consumeNonce(string $nonce, string $deviceId, int $nowMillis): ?AuthNonce
    {
        // One statement, with every condition in the WHERE clause. A
        // read-then-write pair would let two requests both pass the read and
        // spend the same challenge twice.
        $stmt = $this->db->pdo->prepare(
            'UPDATE gateway_auth_nonces SET consumed_at = ?
             WHERE nonce = ? AND device_id = ? AND consumed_at IS NULL AND expires_at > ?',
        );
        $stmt->execute([$nowMillis, $nonce, $deviceId, $nowMillis]);

        if ($stmt->rowCount() !== 1) {
            return null;
        }

        return $this->findNonce($nonce);
    }

    public function findNonce(string $nonce): ?AuthNonce
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_auth_nonces WHERE nonce = ?');
        $stmt->execute([$nonce]);
        $row = $stmt->fetch();

        return $row === false ? null : new AuthNonce(
            nonce: (string) $row['nonce'],
            deviceId: (string) $row['device_id'],
            issuedAtMillis: (int) $row['issued_at'],
            expiresAtMillis: (int) $row['expires_at'],
            consumedAtMillis: $row['consumed_at'] !== null ? (int) $row['consumed_at'] : null,
        );
    }

    // --- tokens ---

    public function saveToken(AccessToken $t): void
    {
        $this->db->pdo->prepare(
            'INSERT INTO gateway_access_tokens (token, device_id, issued_at, expires_at)
             VALUES (?,?,?,?) ON CONFLICT(token) DO NOTHING',
        )->execute([$t->token, $t->deviceId, $t->issuedAtMillis, $t->expiresAtMillis]);
    }

    public function findToken(string $token): ?AccessToken
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_access_tokens WHERE token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch();

        return $row === false ? null : new AccessToken(
            token: (string) $row['token'],
            deviceId: (string) $row['device_id'],
            issuedAtMillis: (int) $row['issued_at'],
            expiresAtMillis: (int) $row['expires_at'],
        );
    }

    public function revokeTokensFor(string $deviceId): int
    {
        $stmt = $this->db->pdo->prepare('DELETE FROM gateway_access_tokens WHERE device_id = ?');
        $stmt->execute([$deviceId]);

        return $stmt->rowCount();
    }

    // --- idempotency ---

    public function findIdempotent(string $key): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT * FROM gateway_idempotency WHERE idempotency_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        return $row === false ? null : [
            'path' => (string) $row['path'],
            'status' => (int) $row['status_code'],
            'body' => (string) $row['body'],
        ];
    }

    public function saveIdempotent(string $key, string $path, int $status, string $body, int $nowMillis): void
    {
        // DO NOTHING, never an update: the stored outcome is the *first*
        // outcome, and a replay must return that rather than overwrite it.
        $this->db->pdo->prepare(
            'INSERT INTO gateway_idempotency (idempotency_key, path, status_code, body, stored_at)
             VALUES (?,?,?,?,?) ON CONFLICT(idempotency_key) DO NOTHING',
        )->execute([$key, $path, $status, $body, $nowMillis]);
    }

    /** @param array<string,mixed> $row */
    private function hydrateDevice(array $row): GatewayDevice
    {
        return new GatewayDevice(
            deviceId: (string) $row['device_id'],
            businessId: (string) $row['business_id'],
            label: (string) $row['label'],
            publicKeySpki: (string) $row['public_key_spki'],
            deviceStatus: DeviceStatus::parse((string) $row['device_status']) ?? DeviceStatus::REVOKED,
            deviceFingerprint: (string) $row['device_fingerprint'],
            androidVersion: (string) $row['android_version'],
            appVersion: (string) $row['app_version'],
            simIdentityHash: (string) $row['sim_identity_hash'],
            registeredMsisdn: (string) $row['registered_msisdn'],
            createdAtMillis: (int) $row['created_at'],
            lastHeartbeatAtMillis: $row['last_heartbeat_at'] !== null ? (int) $row['last_heartbeat_at'] : null,
            lastCarrierName: $row['sim_operator_name'] !== null ? (string) $row['sim_operator_name'] : null,
            lastCarrierNumeric: $row['sim_operator_numeric'] !== null ? (string) $row['sim_operator_numeric'] : null,
            reportedMsisdn: $row['reported_msisdn'] !== null ? (string) $row['reported_msisdn'] : null,
            configVersion: (int) $row['config_version'],
            activatedBy: $row['activated_by'] !== null ? (string) $row['activated_by'] : null,
            activatedAtMillis: $row['activated_at'] !== null ? (int) $row['activated_at'] : null,
            suspendedReason: (string) $row['suspended_reason'],
        );
    }

    /** @param array<string,mixed> $row */
    private function hydrateCode(array $row): EnrolmentCode
    {
        return new EnrolmentCode(
            codeHash: (string) $row['code_hash'],
            businessId: (string) $row['business_id'],
            label: (string) $row['label'],
            registeredMsisdn: (string) $row['registered_msisdn'],
            issuedAtMillis: (int) $row['issued_at'],
            expiresAtMillis: (int) $row['expires_at'],
            usedAtMillis: $row['used_at'] !== null ? (int) $row['used_at'] : null,
            usedByDeviceId: $row['used_by_device_id'] !== null ? (string) $row['used_by_device_id'] : null,
        );
    }
}
