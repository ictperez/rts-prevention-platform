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
