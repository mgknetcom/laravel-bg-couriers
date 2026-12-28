<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

/**
 * A booked courier visit.
 */
final readonly class Pickup
{
    /**
     * @param  list<string>  $trackingNumbers
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $courier,
        public string $id,
        public array $trackingNumbers = [],
        public ?string $from = null,
        public ?string $until = null,
        public array $raw = [],
    ) {}
}
