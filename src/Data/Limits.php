<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use Mgknetcom\BgCouriers\Enums\Destination;

/**
 * Known limits of a courier, as data the app can check before it offers the courier.
 * Null means the courier documents no fixed limit (or it depends on your contract).
 */
final readonly class Limits
{
    /**
     * @param  list<Destination>  $destinations  where the courier delivers
     * @param  ?array{0: int, 1: int, 2: int}  $maxSizeCm  largest parcel, sorted from small to large
     * @param  bool  $pickupWithShipment  creating a shipment already books the collection
     * @param  bool  $flatPrice  there is no price API; the app sets the price
     */
    public function __construct(
        public array $destinations = [Destination::Office, Destination::Address, Destination::Locker],
        public ?float $maxWeightKg = null,
        public ?int $maxParcels = null,
        public ?array $maxSizeCm = null,
        public bool $pickupWithShipment = false,
        public bool $flatPrice = false,
    ) {}

    public function delivers(Destination $destination): bool
    {
        return in_array($destination, $this->destinations, true);
    }

    /** True when the parcel is within the weight and size limits. */
    public function fits(Parcel $parcel): bool
    {
        if ($this->maxWeightKg !== null && $parcel->weightKg > $this->maxWeightKg) {
            return false;
        }

        if ($this->maxSizeCm === null || $parcel->widthCm === null || $parcel->heightCm === null || $parcel->lengthCm === null) {
            return true;
        }

        $size = [$parcel->widthCm, $parcel->heightCm, $parcel->lengthCm];
        sort($size);

        return $size[0] <= $this->maxSizeCm[0] && $size[1] <= $this->maxSizeCm[1] && $size[2] <= $this->maxSizeCm[2];
    }
}
