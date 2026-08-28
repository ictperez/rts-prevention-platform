<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Domain\Gateway\DeviceStatus;
use Rts\Domain\Gateway\GatewayDevice;
use Rts\Domain\Repository\GatewayQueueRepository;
use Rts\Domain\Repository\GatewayRepository;

/**
 * The MVP router: the least-loaded active device for a brand.
 *
 * Selection, in order:
 *
 *  1. **`business_id` must match.** A brand's messages go out from that
 *     brand's number or they do not go out. This is the primary routing key
 *     (§12.2) and the legitimate reason multiple SIMs exist at all.
 *  2. **`ACTIVE` only.** `REGISTERED` means enrolled but not yet trusted by an
 *     operator; everything else means something is wrong. A device that may not
 *     send may not be given work to sit on.
 *  3. **Fewest outstanding messages**, so a second device shares load rather
 *     than idling.
 *  4. **`device_id`** to break ties, so the choice is deterministic and a test
 *     can assert it.
 *
 * Nothing here reads carrier state, block state, or throttling, and the
 * repository offers no method that would return it.
 */
final class HealthiestDeviceRouter implements DeviceRouter
{
    public function __construct(
        private readonly GatewayRepository $devices,
        private readonly GatewayQueueRepository $queue,
    ) {
    }

    public function select(string $businessId, int $nowMillis): ?GatewayDevice
    {
        $eligible = array_values(array_filter(
            $this->devices->devices(200),
            static fn (GatewayDevice $d): bool => $d->businessId === $businessId
                && $d->deviceStatus === DeviceStatus::ACTIVE,
        ));

        if ($eligible === []) {
            return null;
        }

        $load = $this->queue->outstandingCountsByDevice($nowMillis);

        usort($eligible, static function (GatewayDevice $a, GatewayDevice $b) use ($load): int {
            $byLoad = ($load[$a->deviceId] ?? 0) <=> ($load[$b->deviceId] ?? 0);

            return $byLoad !== 0 ? $byLoad : strcmp($a->deviceId, $b->deviceId);
        });

        return $eligible[0];
    }
}
