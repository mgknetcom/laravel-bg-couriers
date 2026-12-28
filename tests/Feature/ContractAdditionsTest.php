<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Limits;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\Street;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\Destination;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

function pickupContact(): Party
{
    return Party::atAddress('Shop Ltd', '0888123456', new Address('Русе', '7000', 'ул. Борисова', '10', cityId: '35'));
}

// Streets

it('lists Econt streets and quarters of a city and filters them locally', function () {
    Http::fake([
        'demo.econt.com/*getStreets.json' => jsonResponse('econt/streets.json'),
        'demo.econt.com/*getQuarters.json' => jsonResponse('econt/quarters.json'),
    ]);

    $econt = BgCouriers::driver('econt');
    $streets = $econt->streets('35', 'борисова');
    $quarters = $econt->streets('35', 'дружба');

    expect($streets)->toHaveCount(1)
        ->and($streets[0])->toBeInstanceOf(Street::class)
        ->and($streets[0]->name)->toBe('ул. Борисова')
        ->and($streets[0]->type)->toBe(StreetType::Street)
        ->and($quarters[0]->type)->toBe(StreetType::Quarter)
        ->and($econt->streets('35', '', 3))->toHaveCount(3);

    // The city list is cached: two HTTP calls for three lookups.
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r['cityID'] === 35);
});

it('searches Speedy streets of a site', function () {
    Http::fake(['api.speedy.bg/v1/location/street' => jsonResponse('speedy/streets.json')]);

    $streets = BgCouriers::driver('speedy')->streets('68134', 'чер');

    expect($streets)->toHaveCount(2)
        ->and($streets[0]->id)->toBe('3065')
        ->and($streets[0]->name)->toBe('ул. ЧЕРКОВНА');

    Http::assertSent(fn (Request $r) => $r['siteId'] === 68134 && $r['name'] === 'чер');
});

it('sends block, entrance, floor, apartment and street id to Speedy', function () {
    Http::fake(['api.speedy.bg/v1/shipment' => jsonResponse('speedy/shipment.json')]);

    BgCouriers::driver('speedy')->createShipment(addressRequest([
        'receiver' => Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'София',
            streetNo: '33',
            block: '12',
            entrance: 'Б',
            floor: '3',
            apartment: '45',
            note: 'звънец 45',
            cityId: '68134',
            streetId: '3065',
        )),
    ]));

    Http::assertSent(function (Request $r) {
        $address = $r->data()['recipient']['address'] ?? [];

        return ($address['streetId'] ?? null) === 3065
            && ! isset($address['streetName'])
            && $address['blockNo'] === '12'
            && $address['entranceNo'] === 'Б'
            && $address['floorNo'] === '3'
            && $address['apartmentNo'] === '45'
            && $address['addressNote'] === 'звънец 45';
    });
});

it('puts the building details into the Econt "other" field', function () {
    Http::fake(['demo.econt.com/*' => jsonResponse('econt/calculate.json')]);

    BgCouriers::driver('econt')->quote(addressRequest([
        'receiver' => Party::atAddress('Test Receiver', '0880000002', new Address('Русе', '7000', 'ул. Борисова', '10', block: '5', floor: '3', cityId: '35')),
    ]));

    Http::assertSent(fn (Request $r) => ($r['label']['receiverAddress']['other'] ?? null) === 'бл. 5, ет. 3');
});

it('says when a courier has no street list', function () {
    BgCouriers::driver('boxnow')->streets('1');
})->throws(UnsupportedOperation::class);

// Cash on delivery agreement

it('adds the Econt cash on delivery agreement when it is configured', function () {
    config()->set('bg-couriers.couriers.econt.cd_agreement', 'CD12345');
    Http::fake(['demo.econt.com/*' => jsonResponse('econt/calculate.json')]);

    BgCouriers::driver('econt')->quote(officeToOfficeRequest());

    Http::assertSent(fn (Request $r) => ($r['label']['services']['cdPayOptionsTemplate'] ?? null) === 'CD12345');
});

it('leaves the agreement out without cash on delivery', function () {
    config()->set('bg-couriers.couriers.econt.cd_agreement', 'CD12345');
    Http::fake(['demo.econt.com/*' => jsonResponse('econt/calculate.json')]);

    BgCouriers::driver('econt')->quote(officeToOfficeRequest(overrides: ['codAmountCents' => null]));

    Http::assertSent(fn (Request $r) => ! isset($r['label']['services']['cdPayOptionsTemplate']));
});

// Multi-parcel

it('sends every parcel to Speedy with its own weight', function () {
    Http::fake(['api.speedy.bg/v1/shipment' => jsonResponse('speedy/shipment.json')]);

    BgCouriers::driver('speedy')->createShipment(officeToOfficeRequest(overrides: [
        'parcels' => [new Parcel(1.5), new Parcel(2.5, 30, 20, 10)],
    ]));

    Http::assertSent(fn (Request $r) => count($r['content']['parcels'] ?? []) === 2 && $r['content']['parcels'][1]['weight'] == 2.5);
});

// Labels

it('prints many Speedy labels in one request and one PDF', function () {
    Http::fake(['api.speedy.bg/v1/print' => Http::response(fixtureText('speedy/label.pdf'), 200, ['Content-Type' => 'application/pdf'])]);

    $labels = BgCouriers::driver('speedy')->labels(['299999990', '299999991'], PaperSize::A4);

    expect($labels)->toHaveCount(1)
        ->and($labels[0]->isPdf())->toBeTrue()
        ->and($labels[0]->covers())->toBe(['299999990', '299999991']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['paperSize'] === 'A4' && count($r['parcels']) === 2);
});

it('downloads one Sameday label per AWB in the size asked for', function () {
    Http::fake([
        'sameday-api-bg.demo.zitec.com/api/authenticate' => jsonResponse('sameday/auth.json'),
        'sameday-api-bg.demo.zitec.com/api/awb/download/*' => Http::response(fixtureText('sameday/label.pdf'), 200, ['Content-Type' => 'application/pdf']),
    ]);

    $labels = BgCouriers::driver('sameday')->labels(['AWB1', 'AWB2'], PaperSize::A4);

    expect($labels)->toHaveCount(2)
        ->and($labels[1]->covers())->toBe(['AWB2']);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/awb/download/AWB2/A4'));
});

// Pickup

it('books an Econt courier visit once, with the contact address', function () {
    Http::fake(['demo.econt.com/*' => jsonResponse('econt/request-courier.json')]);

    $pickup = BgCouriers::driver('econt')->requestPickup(new PickupRequest(
        date: new DateTimeImmutable('2027-01-05'),
        readyFrom: '13:00',
        readyUntil: '17:00',
        trackingNumbers: ['1051602000001'],
        parcels: 2,
        weightKg: 3.5,
        contact: pickupContact(),
    ));

    expect($pickup->id)->toBe('2018040000000954')
        ->and($pickup->from)->toBe('2027-01-05 13:00:00');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'ShipmentService.requestCourier.json')
        && $r['requestTimeFrom'] === '2027-01-05 13:00:00'
        && $r['requestTimeTo'] === '2027-01-05 17:00:00'
        && $r['shipmentPackCount'] === 2
        && $r['attachShipments'] === ['1051602000001']
        && $r['senderAddress']['city']['id'] === 35
        && $r['senderClient']['phones'] === ['0888123456']);
});

it('needs a contact address for an Econt courier visit', function () {
    BgCouriers::driver('econt')->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05')));
})->throws(ValidationFailed::class);

it('never retries a pickup request', function () {
    Http::fake(['api.speedy.bg/*' => Http::response('', 503)]);

    try {
        BgCouriers::driver('speedy')->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05'), trackingNumbers: ['1']));
        test()->fail('Expected CourierUnavailable');
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeTrue();
    }

    Http::assertSentCount(1);
});

it('books a Speedy pickup for the given shipments', function () {
    Http::fake(['api.speedy.bg/v1/pickup' => jsonResponse('speedy/pickup.json')]);

    $pickup = BgCouriers::driver('speedy')->requestPickup(new PickupRequest(
        date: new DateTimeImmutable('2027-01-05 00:00:00', new DateTimeZone('Europe/Sofia')),
        readyFrom: '13:00',
        readyUntil: '17:30',
        trackingNumbers: ['299999990', '299999991'],
        contact: pickupContact(),
    ));

    expect($pickup->id)->toBe('7001234')
        ->and($pickup->trackingNumbers)->toBe(['299999990', '299999991'])
        ->and($pickup->until)->toBe('2027-01-05T17:00:00+0200');

    Http::assertSent(fn (Request $r) => $r['pickupDateTime'] === '2027-01-05T13:00:00+0200'
        && $r['visitEndTime'] === '17:30'
        && $r['pickupScope'] === 'EXPLICIT_SHIPMENT_ID_LIST'
        && $r['explicitShipmentIdList'] === ['299999990', '299999991']
        && $r['phoneNumber'] === ['number' => '0888123456']);
});

it('rejects a pickup window that ends before it starts', function () {
    new PickupRequest(new DateTimeImmutable('2027-01-05'), readyFrom: '17:00', readyUntil: '09:00');
})->throws(InvalidArgumentException::class);

// Limits

it('exposes BOX NOW limits and explains the missing price API', function () {
    $boxnow = BgCouriers::driver('boxnow');
    $limits = $boxnow->limits();

    expect($limits->delivers(Destination::Locker))->toBeTrue()
        ->and($limits->delivers(Destination::Address))->toBeFalse()
        ->and($limits->maxWeightKg)->toBe(20.0)
        ->and($limits->flatPrice)->toBeTrue()
        ->and($limits->fits(new Parcel(5, 60, 30, 40)))->toBeTrue()
        ->and($limits->fits(new Parcel(5, 70, 30, 40)))->toBeFalse()
        ->and($limits->fits(new Parcel(21)))->toBeFalse()
        ->and(fn () => $boxnow->quote(officeToOfficeRequest()))->toThrow(UnsupportedOperation::class, 'flat price');
});

it('has no fixed limits by default', function () {
    $limits = new Limits;

    expect($limits->fits(new Parcel(500, 300, 300, 300)))->toBeTrue()
        ->and($limits->destinations)->toBe([Destination::Office, Destination::Address, Destination::Locker]);
});

// Fake

it('fakes streets, pickups and limits', function () {
    $fake = BgCouriers::fake()
        ->withStreets([new Street('fake', '1', 'ул. Борисова', '35')])
        ->withLimits(new Limits(maxWeightKg: 10));

    $courier = BgCouriers::driver('econt');

    expect($courier->streets('35', 'бор'))->toHaveCount(1)
        ->and($courier->limits()->maxWeightKg)->toBe(10.0)
        ->and($courier->supports(Capability::Pickup))->toBeTrue()
        ->and($courier->labels(['A', 'B']))->toHaveCount(2);

    $courier->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05'), trackingNumbers: ['FAKE00000001']));

    $fake->assertPickupRequested(fn (PickupRequest $r, string $name) => $name === 'econt' && $r->trackingNumbers === ['FAKE00000001']);
});
