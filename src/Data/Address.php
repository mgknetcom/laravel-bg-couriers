<?php

namespace Mgknetcom\BgCouriers\Data;

/**
 * A street address. Couriers identify cities by their own ids, so pass
 * cityId from the same courier's cities() when you have it; otherwise the
 * driver falls back to cityName plus postCode.
 */
final readonly class Address
{
    public function __construct(
        public string $cityName,
        public ?string $postCode = null,
        public ?string $street = null,
        public ?string $streetNo = null,
        public ?string $details = null,
        public ?string $cityId = null,
        public ?string $quarter = null,
        public ?string $region = null,
        public string $countryCode = 'BG',
    ) {}

    public function line(): string
    {
        return trim(implode(' ', array_filter([
            $this->quarter,
            $this->street,
            $this->streetNo,
            $this->details,
        ], fn (?string $part): bool => $part !== null && $part !== '')));
    }
}
