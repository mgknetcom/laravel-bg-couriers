<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

/**
 * A price from the courier. $priceCents is the total. The breakdown fields are filled only when the
 * courier gives that part in its answer; otherwise they are null. The parts do not have to add up to
 * the total: couriers can add surcharges and discounts that are not listed here (see $raw).
 */
final readonly class Quote
{
    /**
     * @param  array<string, mixed>  $raw
     * @param  ?PriceLine  $delivery  the price of the delivery service itself
     * @param  ?PriceLine  $codFee  the fee for cash on delivery
     * @param  ?PriceLine  $insuranceFee  the fee for the declared value (insurance)
     * @param  ?int  $vatCents  the VAT in the total, when the courier gives it
     */
    public function __construct(
        public string $courier,
        public int $priceCents,
        public string $currency = 'EUR',
        public ?string $serviceCode = null,
        public ?string $expectedDelivery = null,
        public array $raw = [],
        public ?PriceLine $delivery = null,
        public ?PriceLine $codFee = null,
        public ?PriceLine $insuranceFee = null,
        public ?int $vatCents = null,
    ) {}

    /** True when the courier gave at least one part of the price. */
    public function hasBreakdown(): bool
    {
        return $this->delivery !== null || $this->codFee !== null || $this->insuranceFee !== null || $this->vatCents !== null;
    }
}
