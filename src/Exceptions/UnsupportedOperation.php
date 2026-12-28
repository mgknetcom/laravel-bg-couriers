<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Exceptions;

use Mgknetcom\BgCouriers\Enums\Capability;

/**
 * The courier cannot do this operation. Check Courier::supports() first.
 */
class UnsupportedOperation extends CourierException
{
    public static function for(string $courier, Capability $capability, ?string $reason = null): self
    {
        return new self($courier, sprintf(
            'The %s driver does not support "%s".%s Check supports() first.',
            $courier,
            $capability->value,
            $reason !== null ? ' '.$reason : '',
        ));
    }
}
