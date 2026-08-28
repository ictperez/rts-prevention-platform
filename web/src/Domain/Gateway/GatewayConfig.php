<?php

declare(strict_types=1);

namespace Rts\Domain\Gateway;

/**
 * Server-side gateway configuration (contract §6).
 *
 * Every default matches `ServerConfig` in the Kotlin bootstrap and the
 * fallbacks in `JsonCodec.decodeEnrolment`. A device that receives a config it
 * cannot read falls back to those same numbers, so agreement here means the
 * device behaves identically whether or not the field arrives.
 */
final readonly class GatewayConfig
{
    public function __construct(
        public int $nonceTtlSeconds = 120,
        public int $tokenTtlSeconds = 900,
        public int $heartbeatIntervalSeconds = 60,
        public int $pollIntervalSeconds = 15,
        public int $pollIdleIntervalSeconds = 60,
        public int $maxLeaseBatch = 5,
        public int $sendMinIntervalSeconds = 8,
        public int $sendWindowMax = 20,
        public int $sendWindowSeconds = 1800,
        public int $dedupRetentionHours = 168,
        public int $localQueueMax = 500,
        public int $configVersion = 1,
        /** How long an enrolment code lives when the operator names no TTL. */
        public int $enrolmentCodeTtlSeconds = 1800,
        /**
         * How long a leased message stays with one device before it may be
         * offered again.
         *
         * Five minutes, read off the contract's own §6.1 example (created
         * 14:28, `lease_expires_at` 14:33) rather than picked. Long enough that
         * a device on poor mobile data can acknowledge; short enough that a
         * handset that died mid-lease does not hold a delivery message past the
         * point where it is still worth sending.
         */
        public int $leaseSeconds = 300,
        /**
         * The largest batch of acks, statuses or inbound messages one request
         * may carry.
         *
         * A bound, not a rate limit: the full rate limiter and circuit breaker
         * are later work. This exists so a single request cannot make the
         * server do unbounded work, which the 256 KB body cap alone does not
         * prevent for small repeated objects.
         */
        public int $maxBatchItems = 200,
    ) {
    }

    /**
     * The `config` object exactly as the device reads it.
     *
     * @return array<string,int>
     */
    public function toWire(): array
    {
        return [
            'heartbeat_interval_seconds' => $this->heartbeatIntervalSeconds,
            'poll_interval_seconds' => $this->pollIntervalSeconds,
            'poll_idle_interval_seconds' => $this->pollIdleIntervalSeconds,
            'max_lease_batch' => $this->maxLeaseBatch,
            'send_min_interval_seconds' => $this->sendMinIntervalSeconds,
            'send_window_max' => $this->sendWindowMax,
            'send_window_seconds' => $this->sendWindowSeconds,
            'dedup_retention_hours' => $this->dedupRetentionHours,
            'local_queue_max' => $this->localQueueMax,
        ];
    }
}
