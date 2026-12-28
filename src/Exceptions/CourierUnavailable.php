<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Exceptions;

use Throwable;

/**
 * Timeout, network error or 5xx. When $outcomeUnknown is true the failed request changed data
 * (for example created a shipment) and the courier may have done it anyway.
 */
class CourierUnavailable extends CourierException
{
    public function __construct(
        string $courier,
        string $message,
        ?int $status = null,
        ?string $courierCode = null,
        ?Throwable $previous = null,
        public readonly bool $outcomeUnknown = false,
    ) {
        parent::__construct($courier, $message, $status, $courierCode, $previous);
    }
}
