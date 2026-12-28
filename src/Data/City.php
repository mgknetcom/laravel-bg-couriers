<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

final readonly class City
{
    /**
     * @param  array<string, mixed>  $raw  the courier answer for this city
     */
    public function __construct(
        public string $courier,
        public string $id,
        public string $name,
        public ?string $nameEn = null,
        public ?string $postCode = null,
        public ?string $region = null,
        public ?string $municipality = null,
        public string $countryCode = 'BG',
        public array $raw = [],
    ) {}
}
