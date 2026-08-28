<?php

declare(strict_types=1);

namespace Rts\Application\Gateway;

use Rts\Domain\Gateway\ApiResult;
use Rts\Domain\Gateway\GatewayDevice;

/**
 * The outcome of authenticating one gateway request.
 *
 * Either a device or a refusal, never both and never neither. A caller cannot
 * accidentally proceed with a null device, because the only accessor for it
 * requires the failure to have been checked first.
 */
final readonly class DeviceAuthentication
{
    private function __construct(
        public ?GatewayDevice $device,
        public ?ApiResult $failure,
    ) {
    }

    public static function of(GatewayDevice $device): self
    {
        return new self($device, null);
    }

    public static function refused(ApiResult $failure): self
    {
        return new self(null, $failure);
    }

    public function failed(): bool
    {
        return $this->failure !== null;
    }

    /** The refusal to return. Only valid when {@see failed()} is true. */
    public function failure(): ApiResult
    {
        if ($this->failure === null) {
            throw new \LogicException('authentication succeeded - there is no failure to return');
        }

        return $this->failure;
    }

    public function device(): GatewayDevice
    {
        if ($this->device === null) {
            throw new \LogicException('authentication failed - check failed() before reading the device');
        }

        return $this->device;
    }
}
