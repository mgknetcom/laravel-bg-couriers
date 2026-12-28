<?php

namespace Mgknetcom\BgCouriers\Exceptions;

use Mgknetcom\BgCouriers\Enums\Capability;

class UnsupportedOperation extends CourierException
{
    public static function for(string $courier, Capability $capability): self
    {
        return new self($courier, sprintf('The %s driver does not support "%s". Check supports() first.', $courier, $capability->value));
    }
}
