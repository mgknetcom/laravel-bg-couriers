<?php

use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * Talks to the public Econt demo (https://demo.econt.com/ee/services/).
 * Off by default. Run with:
 *
 *     BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration
 *
 * The credentials are the public demo ones printed in Econt's documentation.
 * Override with ECONT_DEMO_USERNAME / ECONT_DEMO_PASSWORD if Econt changes them.
 */

beforeEach(function () {
    if (! getenv('BG_COURIERS_ECONT_DEMO')) {
        $this->markTestSkipped('Set BG_COURIERS_ECONT_DEMO=1 to run against the Econt demo.');
    }

    Http::allowStrayRequests();

    config()->set('bg-couriers.cache.enabled', false);
    config()->set('bg-couriers.couriers.econt.sandbox', true);
    config()->set('bg-couriers.couriers.econt.username', getenv('ECONT_DEMO_USERNAME') ?: 'iasp-dev');
    config()->set('bg-couriers.couriers.econt.password', getenv('ECONT_DEMO_PASSWORD') ?: '1Asp-dev');
});

function demoRequest(): ShipmentRequest
{
    return new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', '9035'),
        receiver: Party::atOffice('Test Receiver', '0880000002', '1127'),
        parcels: [new Parcel(1.5)],
        contents: 'Books',
        codAmountCents: 2550,
        declaredValueCents: 2550,
        payer: Payer::Sender,
    );
}

it('finds Ruse and its offices', function () {
    $econt = BgCouriers::driver('econt');
    $ruse = $econt->cities('Русе')[0];
    $offices = $econt->offices($ruse->id);

    expect($ruse->postCode)->toBe('7000')
        ->and($offices)->not->toBeEmpty()
        ->and($offices[0]->cityId)->toBe($ruse->id);
});

it('quotes, creates, labels, tracks and deletes a demo shipment', function () {
    $econt = BgCouriers::driver('econt');

    $quote = $econt->quote(demoRequest());
    expect($quote->priceCents)->toBeGreaterThan(0)->and($quote->currency)->toBe('EUR');

    $shipment = $econt->createShipment(demoRequest());

    try {
        expect($shipment->trackingNumber)->not->toBeEmpty()
            ->and($econt->label($shipment->trackingNumber)->isPdf())->toBeTrue()
            ->and($econt->track($shipment->trackingNumber)[0]->status)->toBe(TrackingStatus::Created);
    } finally {
        $econt->cancel($shipment->trackingNumber);
    }
});

it('quotes a door delivery with the receiver paying', function () {
    $request = new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', '9035'),
        receiver: Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'Русе',
            postCode: '7000',
            street: 'Александровска',
            streetNo: '1',
            cityId: '35',
        )),
        parcels: [new Parcel(2.0, 30, 20, 10)],
        payer: Payer::Receiver,
    );

    expect(BgCouriers::driver('econt')->quote($request)->priceCents)->toBeGreaterThan(0);
});

it('lists streets of Ruse and quotes a door delivery with building details and two parcels', function () {
    $econt = BgCouriers::driver('econt');
    $street = $econt->streets('35', 'Борисова')[0];

    $request = new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', '9035'),
        receiver: Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'Русе',
            postCode: '7000',
            street: $street->name,
            streetNo: '10',
            block: '5',
            entrance: 'А',
            floor: '3',
            apartment: '12',
            cityId: '35',
        )),
        parcels: [new Parcel(1.0), new Parcel(2.0)],
        codAmountCents: 3000,
        declaredValueCents: 3000,
    );

    expect($street->name)->toContain('Борисова')
        ->and($econt->quote($request)->priceCents)->toBeGreaterThan(0);
});

it('returns field errors from the demo', function () {
    $request = new ShipmentRequest(
        sender: Party::atOffice('Test Sender', '0880000001', '9035'),
        receiver: Party::atOffice('Test Receiver', '0880000002', '0'),
        parcels: [new Parcel(1)],
    );

    BgCouriers::driver('econt')->quote($request);
})->throws(ValidationFailed::class);

it('rejects wrong credentials', function () {
    config()->set('bg-couriers.couriers.econt.password', 'wrong');

    BgCouriers::driver('econt')->cities('Русе');
})->throws(AuthenticationFailed::class);
