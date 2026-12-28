<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Exceptions;

use Mgknetcom\BgCouriers\Support\Redactor;
use Throwable;

/**
 * The courier rejected the data. $errors holds the courier messages keyed by
 * the courier field path when the courier gives one, otherwise by index.
 */
class ValidationFailed extends CourierException
{
    /** @var array<string|int, string> */
    public readonly array $errors;

    /**
     * @param  array<string|int, string>  $errors
     */
    public function __construct(
        string $courier,
        string $message,
        array $errors = [],
        ?int $status = null,
        ?string $courierCode = null,
        ?Throwable $previous = null,
    ) {
        $redacted = [];

        // Keys too: some couriers name the field with the value that was wrong.
        foreach ($errors as $field => $error) {
            $redacted[is_string($field) ? Redactor::text($field) : $field] = Redactor::text($error);
        }

        $this->errors = $redacted;

        parent::__construct($courier, $message, $status, $courierCode, $previous);
    }
}
