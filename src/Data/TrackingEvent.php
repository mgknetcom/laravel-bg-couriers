<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use Carbon\CarbonImmutable;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;

final readonly class TrackingEvent
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $courier,
        public TrackingStatus $status,
        public string $description,
        public ?CarbonImmutable $occurredAt = null,
        public ?string $location = null,
        public ?string $code = null,
        public array $raw = [],
    ) {}
}
