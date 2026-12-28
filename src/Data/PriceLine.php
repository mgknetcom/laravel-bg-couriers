<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

/**
 * One part of a quote, in cents, in the currency of the quote.
 *
 * $vatPercent is set only when the courier gives the amount before VAT together with the VAT rate
 * (20.0 for 20%, 0.0 for an amount without VAT). Then withVatCents() is the amount on the same basis
 * as Quote::$priceCents. When it is null the amount is exactly as the courier gives it; the courier
 * page in the docs says how it relates to the total.
 */
final readonly class PriceLine
{
    public function __construct(
        public int $amountCents,
        public ?float $vatPercent = null,
    ) {}

    /** The amount with its VAT added, or null when the courier gives no VAT rate for it. */
    public function withVatCents(): ?int
    {
        if ($this->vatPercent === null) {
            return null;
        }

        return (int) round($this->amountCents * (1 + $this->vatPercent / 100));
    }
}
