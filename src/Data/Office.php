<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use Mgknetcom\BgCouriers\Enums\OfficeType;

final readonly class Office
{
    /**
     * @param  array<string, string>  $workingHours  keys "mon" to "sun", values like "09:00-18:00"; best effort
     * @param  array<string, mixed>  $raw  the courier answer for this office
     */
    public function __construct(
        public string $courier,
        public string $id,
        public OfficeType $type,
        public string $name,
        public ?string $cityId = null,
        public ?string $cityName = null,
        public ?string $postCode = null,
        public ?string $address = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public array $workingHours = [],
        public array $raw = [],
    ) {}

    public function isLocker(): bool
    {
        return $this->type === OfficeType::Locker;
    }
}
