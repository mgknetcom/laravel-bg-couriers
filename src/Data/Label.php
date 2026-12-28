<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

/**
 * A printable label. One label can hold several shipments when the courier prints them together;
 * covers() lists them.
 */
final readonly class Label
{
    /**
     * @param  list<string>  $trackingNumbers  all shipments in this document, when more than one
     */
    public function __construct(
        public string $courier,
        public string $trackingNumber,
        public string $contents,
        public string $mimeType = 'application/pdf',
        public array $trackingNumbers = [],
    ) {}

    public function isPdf(): bool
    {
        return str_starts_with($this->contents, '%PDF');
    }

    /**
     * @return list<string>
     */
    public function covers(): array
    {
        return $this->trackingNumbers !== [] ? $this->trackingNumbers : [$this->trackingNumber];
    }
}
