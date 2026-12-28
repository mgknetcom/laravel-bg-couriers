<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Asks the courier to collect shipments. Times are "HH:MM" on $date.
 */
final readonly class PickupRequest
{
    /**
     * @param  list<string>  $trackingNumbers  shipments to collect; some couriers need them
     * @param  ?Party  $contact  who hands over the parcels and where (needed by some couriers)
     * @param  array<string, mixed>  $options  merged last into the courier request
     */
    public function __construct(
        public DateTimeInterface $date,
        public string $readyFrom = '09:00',
        public string $readyUntil = '17:00',
        public array $trackingNumbers = [],
        public ?int $parcels = null,
        public ?float $weightKg = null,
        public ?Party $contact = null,
        public ?string $note = null,
        public array $options = [],
    ) {
        foreach ([$readyFrom, $readyUntil] as $time) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                throw new InvalidArgumentException('Pickup times must look like "09:30".');
            }
        }

        if ($readyFrom >= $readyUntil) {
            throw new InvalidArgumentException('The pickup window must end after it starts.');
        }

        if ($parcels !== null && $parcels < 1) {
            throw new InvalidArgumentException('A pickup needs at least one parcel.');
        }

        if ($weightKg !== null && (! is_finite($weightKg) || $weightKg <= 0)) {
            throw new InvalidArgumentException('Pickup weight must be greater than zero.');
        }
    }

    public function from(): string
    {
        return $this->date->format('Y-m-d').' '.$this->readyFrom.':00';
    }

    public function until(): string
    {
        return $this->date->format('Y-m-d').' '.$this->readyUntil.':00';
    }
}
