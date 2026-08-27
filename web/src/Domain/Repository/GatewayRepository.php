<?php

declare(strict_types=1);

namespace Rts\Domain\Repository;

use Rts\Domain\Gateway\AccessToken;
use Rts\Domain\Gateway\AuthNonce;
use Rts\Domain\Gateway\EnrolmentCode;
use Rts\Domain\Gateway\GatewayDevice;

/**
 * Gateway device state (DATA_MODEL.md §4.16a).
 *
 * Note what these methods do **not** offer: nothing takes or returns a raw
 * enrolment code, and nothing returns a token's plaintext by device. Codes are
 * looked up by hash, and a token is only ever presented by the holder.
 *
 * `redeemCode` and `consumeNonce` are single calls rather than read-then-write
 * pairs because both must be atomic: two devices racing on one code, or one
 * device replaying a nonce, is exactly what single-use has to survive.
 */
interface GatewayRepository
{
    // --- devices ---

    public function saveDevice(GatewayDevice $device): void;

    public function findDevice(string $deviceId): ?GatewayDevice;

    /** @return list<GatewayDevice> oldest first */
    public function devices(int $limit = 200): array;

    // --- enrolment codes ---

    public function saveEnrolmentCode(EnrolmentCode $code): void;

    public function findEnrolmentCode(string $codeHash): ?EnrolmentCode;

    /**
     * Redeems a code and registers the device, atomically.
     *
     * Returns null when the code is unknown, already used, or expired - one
     * outcome for all three, because the caller must not be able to tell them
     * apart either.
     *
     * @param callable(EnrolmentCode):GatewayDevice $buildDevice
     */
    public function redeemCode(string $codeHash, int $nowMillis, callable $buildDevice): ?GatewayDevice;

    // --- nonces ---

    public function saveNonce(AuthNonce $nonce): void;

    /** Consumes atomically. Null when unknown, wrong device, used or expired. */
    public function consumeNonce(string $nonce, string $deviceId, int $nowMillis): ?AuthNonce;

    public function findNonce(string $nonce): ?AuthNonce;

    // --- tokens ---

    public function saveToken(AccessToken $token): void;

    public function findToken(string $token): ?AccessToken;

    /** Called when a device is suspended or revoked: its tokens die with it. */
    public function revokeTokensFor(string $deviceId): int;

    // --- idempotency (contract §11.5) ---

    /**
     * @return array{path:string,status:int,body:string}|null the original outcome
     */
    public function findIdempotent(string $key): ?array;

    public function saveIdempotent(string $key, string $path, int $status, string $body, int $nowMillis): void;
}
