<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use Mgknetcom\BgCouriers\Enums\StreetType;

/**
 * A street or a quarter from the courier's own list. Put the id in Address::$streetId or $quarterId.
 */
final readonly class Street
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $courier,
        public string $id,
        public string $name,
        public ?string $cityId = null,
        public StreetType $type = StreetType::Street,
        public ?string $nameEn = null,
        public array $raw = [],
    ) {}
}
