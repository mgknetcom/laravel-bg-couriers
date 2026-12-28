<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Exceptions;

class MissingConfiguration extends CourierException
{
    public static function key(string $courier, string $key): self
    {
        return new self($courier, sprintf('Missing config value bg-couriers.couriers.%s.%s.', $courier, $key));
    }
}
