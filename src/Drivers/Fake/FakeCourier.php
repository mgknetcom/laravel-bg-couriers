<?php

namespace Mgknetcom\BgCouriers\Drivers\Fake;

use Carbon\CarbonImmutable;
use Closure;
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * In-memory courier for your application tests. No HTTP at all.
 *
 *     $fake = BgCouriers::fake()->withQuote(650);
 *     // ... run your code ...
 *     $fake->assertShipmentCreated(fn (ShipmentRequest $r) => $r->codAmountCents === 2500);
 */
class FakeCourier implements Courier
{
    private string $name = 'fake';

    /** @var list<Capability> */
    private array $capabilities;

    /** @var list<City> */
    private array $cities = [];

    /** @var list<Office> */
    private array $offices = [];

    private int $quoteCents = 500;

    /** @var array<string, list<TrackingEvent>> */
    private array $tracking = [];

    /** @var list<array{courier: string, request: ShipmentRequest, shipment: Shipment}> */
    private array $created = [];

    /** @var list<string> */
    private array $cancelled = [];

    private ?Throwable $failure = null;

    private int $sequence = 0;

    public function __construct()
    {
        $this->capabilities = Capability::cases();
    }

    /** Called by the manager so recorded data knows which courier was asked. */
    public function as(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    /**
     * @param  list<Capability>  $capabilities
     */
    public function withCapabilities(array $capabilities): static
    {
        $this->capabilities = $capabilities;

        return $this;
    }

    /**
     * @param  list<City>  $cities
     */
    public function withCities(array $cities): static
    {
        $this->cities = $cities;

        return $this;
    }

    /**
     * Offices and lockers together; they are split by Office::$type.
     *
     * @param  list<Office>  $offices
     */
    public function withOffices(array $offices): static
    {
        $this->offices = $offices;

        return $this;
    }

    public function withQuote(int $priceCents): static
    {
        $this->quoteCents = $priceCents;

        return $this;
    }

    /**
     * @param  list<TrackingEvent>  $events
     */
    public function withTracking(string $trackingNumber, array $events): static
    {
        $this->tracking[$trackingNumber] = $events;

        return $this;
    }

    /** The next call throws this exception once. */
    public function failNextWith(Throwable $exception): static
    {
        $this->failure = $exception;

        return $this;
    }

    public function cities(string $query, int $limit = 20): array
    {
        $this->guard(Capability::Cities);

        return array_slice(array_values(array_filter(
            $this->cities,
            fn (City $city): bool => $query === '' || mb_stripos($city->name, $query) !== false || $city->postCode === $query,
        )), 0, $limit);
    }

    public function offices(?string $cityId = null): array
    {
        $this->guard(Capability::Offices);

        return $this->filter(OfficeType::Office, $cityId);
    }

    public function lockers(?string $cityId = null): array
    {
        $this->guard(Capability::Lockers);

        return $this->filter(OfficeType::Locker, $cityId);
    }

    public function quote(ShipmentRequest $request): Quote
    {
        $this->guard(Capability::Quote);

        return new Quote($this->name, $this->quoteCents, $request->currency, $request->serviceCode);
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $this->guard(Capability::CreateShipment);

        $number = sprintf('FAKE%08d', ++$this->sequence);
        $shipment = new Shipment(
            courier: $this->name,
            trackingNumber: $number,
            parcelIds: [$number],
            price: new Quote($this->name, $this->quoteCents, $request->currency, $request->serviceCode),
        );

        $this->created[] = ['courier' => $this->name, 'request' => $request, 'shipment' => $shipment];
        $this->tracking[$number] ??= [
            new TrackingEvent($this->name, TrackingStatus::Created, 'Shipment created', CarbonImmutable::now(), code: 'created'),
        ];

        return $shipment;
    }

    public function label(string $trackingNumber): Label
    {
        $this->guard(Capability::Label);

        return new Label($this->name, $trackingNumber, "%PDF-1.4\n% fake label for {$trackingNumber}\n%%EOF\n");
    }

    public function track(string $trackingNumber): array
    {
        $this->guard(Capability::Tracking);

        return $this->tracking[$trackingNumber] ?? [];
    }

    public function cancel(string $trackingNumber): void
    {
        $this->guard(Capability::Cancel);

        $this->cancelled[] = $trackingNumber;
    }

    /**
     * @return list<Shipment>
     */
    public function shipments(): array
    {
        return array_map(fn (array $row): Shipment => $row['shipment'], $this->created);
    }

    /**
     * @param  (Closure(ShipmentRequest, string): bool)|null  $callback  gets the request and the courier name
     */
    public function assertShipmentCreated(?Closure $callback = null, int $times = 1): void
    {
        $matching = array_filter(
            $this->created,
            fn (array $row): bool => $callback === null || $callback($row['request'], $row['courier']),
        );

        Assert::assertCount($times, $matching, sprintf('Expected %d matching shipment(s), found %d.', $times, count($matching)));
    }

    public function assertNothingCreated(): void
    {
        Assert::assertSame([], $this->created, 'Expected no shipments, but some were created.');
    }

    public function assertCancelled(string $trackingNumber): void
    {
        Assert::assertContains($trackingNumber, $this->cancelled, "Shipment {$trackingNumber} was not cancelled.");
    }

    private function guard(Capability $capability): void
    {
        if ($this->failure !== null) {
            $failure = $this->failure;
            $this->failure = null;

            throw $failure;
        }

        if (! $this->supports($capability)) {
            throw UnsupportedOperation::for($this->name, $capability);
        }
    }

    /**
     * @return list<Office>
     */
    private function filter(OfficeType $type, ?string $cityId): array
    {
        return array_values(array_filter(
            $this->offices,
            fn (Office $office): bool => $office->type === $type && ($cityId === null || $office->cityId === $cityId),
        ));
    }
}
