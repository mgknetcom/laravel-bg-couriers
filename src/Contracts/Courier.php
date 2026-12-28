<?php

namespace Mgknetcom\BgCouriers\Contracts;

use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Enums\Capability;

/**
 * The common operations of a Bulgarian courier. A driver that cannot do an
 * operation throws UnsupportedOperation; check supports() before calling.
 */
interface Courier
{
    public function name(): string;

    /** @return list<Capability> */
    public function capabilities(): array;

    public function supports(Capability $capability): bool;

    /**
     * Search settlements by name or post code.
     *
     * @return list<City>
     */
    public function cities(string $query, int $limit = 20): array;

    /**
     * Staffed offices and partner points. Filter by the courier city id.
     *
     * @return list<Office>
     */
    public function offices(?string $cityId = null): array;

    /**
     * Automated parcel lockers. Filter by the courier city id (BOX NOW: post code).
     *
     * @return list<Office>
     */
    public function lockers(?string $cityId = null): array;

    public function quote(ShipmentRequest $request): Quote;

    public function createShipment(ShipmentRequest $request): Shipment;

    public function label(string $trackingNumber): Label;

    /**
     * Oldest event first.
     *
     * @return list<TrackingEvent>
     */
    public function track(string $trackingNumber): array;

    public function cancel(string $trackingNumber): void;
}
