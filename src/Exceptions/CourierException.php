<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Exceptions;

use Mgknetcom\BgCouriers\Support\Redactor;
use RuntimeException;
use Throwable;

/**
 * Base for every error this package throws. Messages are passed through the
 * Redactor, so phone numbers, emails and secrets do not end up in logs.
 */
class CourierException extends RuntimeException
{
    public function __construct(
        public readonly string $courier,
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $courierCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct('['.$courier.'] '.Redactor::text($message), $status ?? 0, $previous);
    }
}
