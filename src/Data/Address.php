<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use InvalidArgumentException;

/**
 * A street address. Ids (cityId, streetId, quarterId) are the courier's own ids, from cities() and
 * streets() of the same courier; couriers with a street list deliver more reliably with them.
 */
final readonly class Address
{
    public function __construct(
        public string $cityName,
        public ?string $postCode = null,
        public ?string $street = null,
        public ?string $streetNo = null,
        public ?string $block = null,
        public ?string $entrance = null,
        public ?string $floor = null,
        public ?string $apartment = null,
        public ?string $note = null,
        public ?string $cityId = null,
        public ?string $streetId = null,
        public ?string $quarter = null,
        public ?string $quarterId = null,
        public ?string $region = null,
        public string $countryCode = 'BG',
    ) {
        if (trim($cityName) === '') {
            throw new InvalidArgumentException('An address needs a city name.');
        }
    }

    /** The whole address after the city, e.g. "Център ул. Борисова 10 бл. 5, вх. А". */
    public function line(): string
    {
        return self::join(' ', [$this->quarter, $this->street, $this->streetNo, $this->details()]);
    }

    /** Block, entrance, floor, apartment and note, for couriers with one free text field. */
    public function details(): ?string
    {
        $details = self::join(', ', [
            $this->block !== null && $this->block !== '' ? 'бл. '.$this->block : null,
            $this->entrance !== null && $this->entrance !== '' ? 'вх. '.$this->entrance : null,
            $this->floor !== null && $this->floor !== '' ? 'ет. '.$this->floor : null,
            $this->apartment !== null && $this->apartment !== '' ? 'ап. '.$this->apartment : null,
            $this->note,
        ]);

        return $details === '' ? null : $details;
    }

    /**
     * @param  list<?string>  $parts
     */
    private static function join(string $glue, array $parts): string
    {
        return trim(implode($glue, array_filter($parts, fn (?string $part): bool => $part !== null && trim($part) !== '')));
    }
}
