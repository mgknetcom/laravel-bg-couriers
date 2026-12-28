<?php

namespace Mgknetcom\BgCouriers\Data;

final readonly class Label
{
    public function __construct(
        public string $courier,
        public string $trackingNumber,
        public string $contents,
        public string $mimeType = 'application/pdf',
    ) {}

    public function isPdf(): bool
    {
        return str_starts_with($this->contents, '%PDF');
    }
}
