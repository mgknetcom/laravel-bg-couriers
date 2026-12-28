<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use InvalidArgumentException;

/**
 * One physical package. Weight in kilograms, sizes in centimetres.
 */
final readonly class Parcel
{
    public function __construct(
        public float $weightKg,
        public ?int $widthCm = null,
        public ?int $heightCm = null,
        public ?int $lengthCm = null,
        public ?string $reference = null,
    ) {
        if (! is_finite($weightKg) || $weightKg <= 0) {
            throw new InvalidArgumentException('Parcel weight must be greater than zero.');
        }

        foreach (['width' => $widthCm, 'height' => $heightCm, 'length' => $lengthCm] as $side => $cm) {
            if ($cm !== null && $cm <= 0) {
                throw new InvalidArgumentException("Parcel {$side} must be greater than zero.");
            }
        }
    }
}
