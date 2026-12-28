<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

final readonly class Quote
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $courier,
        public int $priceCents,
        public string $currency = 'EUR',
        public ?string $serviceCode = null,
        public ?string $expectedDelivery = null,
        public array $raw = [],
    ) {}
}
