<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

final readonly class Shipment
{
    /**
     * @param  list<string>  $parcelIds
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $courier,
        public string $trackingNumber,
        public array $parcelIds = [],
        public ?Quote $price = null,
        public ?string $labelUrl = null,
        public array $raw = [],
    ) {}
}
