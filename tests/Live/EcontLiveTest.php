<?php

use Carbon\CarbonImmutable;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;
use Mgknetcom\BgCouriers\Tests\Support\Recorder;

/*
 * The public Econt demo (https://demo.econt.com/ee/services/), recorded.
 *
 * By default these tests replay tests/Fixtures/econt/live/*.json with no network. To call the demo
 * and record new answers:
 *
 *     BG_COURIERS_RECORD=1 vendor/bin/pest --group=live
 *
 * The login is the public demo one from Econt's documentation; ECONT_DEMO_USERNAME and
 * ECONT_DEMO_PASSWORD override it. Every shipment created here is deleted again.
 */

const RUSE = '35';

const RUSE_OFFICE = '9035';

const SOFIA_OFFICE = '1127';

beforeEach(function () {
    config()->set('bg-couriers.couriers.econt.sandbox', true);
    config()->set('bg-couriers.couriers.econt.username', getenv('ECONT_DEMO_USERNAME') ?: 'iasp-dev');
    config()->set('bg-couriers.couriers.econt.password', getenv('ECONT_DEMO_PASSWORD') ?: '1Asp-dev');
});

afterEach(function () {
    $this->recorder?->finish();
});

function ruseAddress(?string $street = 'Александровска'): Address
{
    return new Address(
        cityName: 'Русе',
        postCode: '7000',
        street: $street,
        streetNo: '10',
        block: '5',
        entrance: 'А',
        floor: '3',
        apartment: '12',
        note: 'Live test',
        cityId: RUSE,
    );
}

function liveOfficeRequest(): ShipmentRequest
{
    return new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', RUSE_OFFICE),
        receiver: Party::atOffice('Test Receiver', '0880000002', SOFIA_OFFICE),
        parcels: [new Parcel(1.5)],
        contents: 'Books',
        codAmountCents: 2550,
        declaredValueCents: 2550,
        payer: Payer::Sender,
        reference: 'live-test',
    );
}

it('lists cities, offices, lockers, streets and quarters', function () {
    $this->recorder = Recorder::start('econt/live/lists', ['"id":'.RUSE.',', 'Борисова', 'Дружба']);
    $econt = BgCouriers::driver('econt');

    $ruse = $econt->cities('Русе')[0];
    $offices = $econt->offices(RUSE);
    $streets = $econt->streets(RUSE, 'Борисова');
    $quarters = $econt->streets(RUSE, 'Дружба');

    expect($ruse->id)->toBe(RUSE)
        ->and($ruse->postCode)->toBe('7000')
        ->and($offices)->not->toBeEmpty()
        ->and(array_map(fn ($o) => $o->cityId, $offices))->each->toBe(RUSE)
        ->and($econt->lockers(RUSE))->each->toHaveProperty('cityId', RUSE)
        ->and($streets[0]->name)->toContain('Борисова')
        ->and($quarters[0]->type)->toBe(StreetType::Quarter);
});

it('quotes office and door deliveries, with two parcels and the receiver paying', function () {
    $this->recorder = Recorder::start('econt/live/quotes');
    $econt = BgCouriers::driver('econt');

    $office = $econt->quote(liveOfficeRequest());
    $door = $econt->quote(new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', RUSE_OFFICE),
        receiver: Party::atAddress('Test Receiver', '0880000002', ruseAddress()),
        parcels: [new Parcel(1.0, 30, 20, 10), new Parcel(2.0)],
        codAmountCents: 3000,
        declaredValueCents: 3000,
        payer: Payer::Receiver,
    ));

    expect($office->priceCents)->toBeGreaterThan(0)
        ->and($office->currency)->toBe('EUR')
        ->and($door->priceCents)->toBeGreaterThan($office->priceCents)
        ->and($office->delivery?->amountCents)->toBeGreaterThan(0)
        ->and($office->codFee?->amountCents)->toBeGreaterThan(0)
        ->and($office->insuranceFee?->amountCents)->toBeGreaterThan(0)
        ->and($door->codFee)->not->toBeNull();
});

it('creates, labels, tracks and deletes an office to office shipment', function () {
    $this->recorder = Recorder::start('econt/live/office-shipment');
    $econt = BgCouriers::driver('econt');

    $shipment = $econt->createShipment(liveOfficeRequest());

    try {
        expect($shipment->trackingNumber)->not->toBeEmpty()
            ->and($shipment->price?->priceCents)->toBeGreaterThan(0)
            ->and($econt->label($shipment->trackingNumber)->isPdf())->toBeTrue()
            ->and($econt->track($shipment->trackingNumber)[0]->status)->toBe(TrackingStatus::Created);
    } finally {
        $econt->cancel($shipment->trackingNumber);
    }
});

it('creates a two parcel door shipment, requests a courier for it and deletes it', function () {
    $this->recorder = Recorder::start('econt/live/door-shipment-pickup');
    $econt = BgCouriers::driver('econt');
    $sender = Party::atAddress('Test Sender', '0880000001', ruseAddress());

    $shipment = $econt->createShipment(new ShipmentRequest(
        sender: $sender,
        receiver: Party::atAddress('Test Receiver', '0880000002', new Address('Русе', '7000', 'Борисова', '20', cityId: RUSE)),
        parcels: [new Parcel(1.0), new Parcel(2.0)],
        contents: 'Books',
        payer: Payer::Receiver,
    ));

    try {
        $day = CarbonImmutable::tomorrow('Europe/Sofia');
        $pickup = $econt->requestPickup(new PickupRequest(
            date: $day->isWeekend() ? $day->nextWeekday() : $day,
            readyFrom: '10:00',
            readyUntil: '17:00',
            trackingNumbers: [$shipment->trackingNumber],
            parcels: 2,
            weightKg: 3.0,
            contact: $sender,
        ));

        expect($shipment->trackingNumber)->not->toBeEmpty()
            ->and($pickup->id)->not->toBeEmpty();
    } finally {
        $econt->cancel($shipment->trackingNumber);
    }
});

it('returns field errors', function () {
    $this->recorder = Recorder::start('econt/live/field-error');

    BgCouriers::driver('econt')->quote(new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', RUSE_OFFICE),
        receiver: Party::atOffice('Test Receiver', '0880000002', '0'),
        parcels: [new Parcel(1)],
    ));
})->throws(ValidationFailed::class);

it('rejects a wrong password', function () {
    $this->recorder = Recorder::start('econt/live/wrong-password');
    config()->set('bg-couriers.couriers.econt.password', 'wrong');

    BgCouriers::driver('econt')->cities('Русе');
})->throws(AuthenticationFailed::class);
