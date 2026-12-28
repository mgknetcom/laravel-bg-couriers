<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Contracts;

use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Limits;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Pickup;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\Street;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\PaperSize;

/**
 * One courier. Operations a courier cannot do throw UnsupportedOperation; check supports() first.
 */
interface Courier
{
    public function name(): string;

    /** @return list<Capability> */
    public function capabilities(): array;

    public function supports(Capability $capability): bool;

    /** Weight, size and destination limits, as data. */
    public function limits(): Limits;

    /**
     * Search settlements by name or post code.
     *
     * @return list<City>
     */
    public function cities(string $query, int $limit = 20): array;

    /**
     * Streets and quarters of a city from the courier's own list. Filter by part of the name.
     *
     * @return list<Street>
     */
    public function streets(string $cityId, string $query = '', int $limit = 20): array;

    /**
     * Staffed offices and partner points. Filter by the courier city id.
     *
     * @return list<Office>
     */
    public function offices(?string $cityId = null): array;

    /**
     * Automated parcel lockers. Filter by the courier city id (BOX NOW: post code or city name).
     *
     * @return list<Office>
     */
    public function lockers(?string $cityId = null): array;

    public function quote(ShipmentRequest $request): Quote;

    /** Sent once, never retried. See CourierUnavailable::$outcomeUnknown. */
    public function createShipment(ShipmentRequest $request): Shipment;

    public function label(string $trackingNumber, ?PaperSize $size = null): Label;

    /**
     * Labels for many shipments. Couriers that print in bulk return one document for all of them
     * (see Label::covers()); the others return one label per shipment. Merging PDFs is left to the app.
     *
     * @param  list<string>  $trackingNumbers
     * @return list<Label>
     */
    public function labels(array $trackingNumbers, ?PaperSize $size = null): array;

    /**
     * Oldest event first.
     *
     * @return list<TrackingEvent>
     */
    public function track(string $trackingNumber): array;

    public function cancel(string $trackingNumber): void;

    /** Books a courier visit to collect shipments. Sent once, never retried. */
    public function requestPickup(PickupRequest $request): Pickup;
}
