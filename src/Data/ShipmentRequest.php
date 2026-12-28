<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use InvalidArgumentException;
use Mgknetcom\BgCouriers\Enums\Payer;

/**
 * Everything needed to quote or create a shipment. Money is in cents.
 *
 * "options" is merged last into the courier request body, so you can pass
 * courier specific fields without waiting for a new version of this package.
 */
final readonly class ShipmentRequest
{
    /**
     * @param  list<Parcel>  $parcels
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public Party $sender,
        public Party $receiver,
        public array $parcels,
        public string $contents = 'Goods',
        public ?int $codAmountCents = null,
        public ?int $declaredValueCents = null,
        public Payer $payer = Payer::Receiver,
        public ?string $reference = null,
        public ?string $serviceCode = null,
        public string $currency = 'EUR',
        public array $options = [],
    ) {
        if ($parcels === []) {
            throw new InvalidArgumentException('A shipment needs at least one parcel.');
        }

        if (! array_is_list($parcels) || array_filter($parcels, fn (mixed $parcel): bool => ! $parcel instanceof Parcel) !== []) {
            throw new InvalidArgumentException('Parcels must be a list of Parcel objects.');
        }

        if ($codAmountCents !== null && $codAmountCents < 0) {
            throw new InvalidArgumentException('Cash on delivery cannot be negative.');
        }

        if ($declaredValueCents !== null && $declaredValueCents < 0) {
            throw new InvalidArgumentException('Declared value cannot be negative.');
        }
    }

    public function totalWeightKg(): float
    {
        return round(array_sum(array_map(fn (Parcel $parcel): float => $parcel->weightKg, $this->parcels)), 3);
    }

    public function hasCod(): bool
    {
        return $this->codAmountCents !== null && $this->codAmountCents > 0;
    }

    public function hasDeclaredValue(): bool
    {
        return $this->declaredValueCents !== null && $this->declaredValueCents > 0;
    }
}
