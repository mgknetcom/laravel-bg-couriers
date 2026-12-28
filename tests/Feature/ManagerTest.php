<?php

use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\BgCouriersManager;
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Drivers\BoxNow\BoxNowDriver;
use Mgknetcom\BgCouriers\Drivers\Econt\EcontDriver;
use Mgknetcom\BgCouriers\Drivers\Fake\FakeCourier;
use Mgknetcom\BgCouriers\Drivers\Sameday\SamedayDriver;
use Mgknetcom\BgCouriers\Drivers\Speedy\SpeedyDriver;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

it('resolves every driver by name', function (string $name, string $class) {
    expect(BgCouriers::driver($name))->toBeInstanceOf($class)
        ->and(BgCouriers::driver($name)->name())->toBe($name);
})->with([
    ['econt', EcontDriver::class],
    ['speedy', SpeedyDriver::class],
    ['boxnow', BoxNowDriver::class],
    ['sameday', SamedayDriver::class],
    ['fake', FakeCourier::class],
]);

it('uses the default driver from config', function () {
    config()->set('bg-couriers.default', 'speedy');

    expect(app(BgCouriersManager::class)->courier())->toBeInstanceOf(SpeedyDriver::class)
        ->and(app(Courier::class))->toBeInstanceOf(SpeedyDriver::class);
});

it('lists the configured couriers', function () {
    expect(BgCouriers::available())->toBe(['econt', 'speedy', 'boxnow', 'sameday', 'expressone', 'evropat', 'fake']);
});

it('can be extended with a custom courier', function () {
    BgCouriers::extend('evropat', fn () => (new FakeCourier)->as('evropat'));

    expect(BgCouriers::driver('evropat')->name())->toBe('evropat');
});

it('rejects an unknown courier', function () {
    BgCouriers::driver('pigeon');
})->throws(InvalidArgumentException::class);

it('merges the package config', function () {
    expect(config('bg-couriers.couriers.econt.base_url.sandbox'))->toBe('https://demo.econt.com/ee/services')
        ->and(config('bg-couriers.cache.ttl'))->toBe(86400);
});

it('fakes every courier for app tests without HTTP', function () {
    Http::fake();
    $fake = BgCouriers::fake()
        ->withQuote(650)
        ->withOffices([
            new Office('econt', '1127', OfficeType::Office, 'Office', cityId: '41'),
            new Office('econt', 'L1', OfficeType::Locker, 'Locker', cityId: '41'),
        ]);

    $econt = BgCouriers::driver('econt');
    $shipment = $econt->createShipment(officeToOfficeRequest());

    expect(BgCouriers::isFaking())->toBeTrue()
        ->and($econt->quote(officeToOfficeRequest())->priceCents)->toBe(650)
        ->and($econt->offices('41'))->toHaveCount(1)
        ->and($econt->lockers())->toHaveCount(1)
        ->and($shipment->courier)->toBe('econt')
        ->and($econt->track($shipment->trackingNumber))->toHaveCount(1)
        ->and($econt->label($shipment->trackingNumber)->isPdf())->toBeTrue();

    $econt->cancel($shipment->trackingNumber);

    $fake->assertShipmentCreated(fn (ShipmentRequest $r, string $courier) => $courier === 'econt' && $r->codAmountCents === 2550);
    $fake->assertCancelled($shipment->trackingNumber);
    expect($fake->shipments())->toHaveCount(1);
    Http::assertNothingSent();
});

it('lets the fake fail and drop capabilities', function () {
    $fake = BgCouriers::fake()->withCapabilities([Capability::Lockers]);

    expect(fn () => BgCouriers::driver('boxnow')->quote(officeToOfficeRequest()))->toThrow(UnsupportedOperation::class);

    $fake->failNextWith(new CourierUnavailable('boxnow', 'down'));

    expect(fn () => BgCouriers::driver('boxnow')->lockers())->toThrow(CourierUnavailable::class)
        ->and(BgCouriers::driver('boxnow')->lockers())->toBe([]);

    $fake->assertNothingCreated();
});
