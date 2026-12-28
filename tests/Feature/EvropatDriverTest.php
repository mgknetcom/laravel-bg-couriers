<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\Destination;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const EVROPAT = 'https://api.evropat.com/';

function evropatDoorRequest(): ShipmentRequest
{
    return addressRequest([
        'sender' => Party::atOffice('Test Sender', '0880000001', '605'),
        'receiver' => Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'София',
            street: 'бул. витоша',
            streetNo: '1',
            block: '5',
            entrance: 'А',
            floor: '3',
            apartment: '12',
            note: 'звънец 12',
            cityId: '273',
            streetId: '133200',
        ), 'receiver@example.test'),
        'parcels' => [new Parcel(1.0), new Parcel(2.0)],
        'codAmountCents' => 2550,
        'declaredValueCents' => 2000,
        'payer' => Payer::Receiver,
    ]);
}

beforeEach(function () {
    config()->set('bg-couriers.couriers.evropat.api_key', 'evropat-key');
});

it('delivers to offices and addresses only', function () {
    $evropat = BgCouriers::driver('evropat');

    expect($evropat->supports(Capability::Lockers))->toBeFalse()
        ->and($evropat->limits()->delivers(Destination::Locker))->toBeFalse()
        ->and($evropat->limits()->maxParcels)->toBe(10)
        ->and(fn () => $evropat->lockers())->toThrow(UnsupportedOperation::class);
});

it('searches cities with the API key in the body', function () {
    Http::fake([EVROPAT.'getdestinations' => jsonResponse('evropat/destinations.json')]);

    $cities = BgCouriers::driver('evropat')->cities('Плов', 5);

    expect($cities[0]->id)->toBe('3792')
        ->and($cities[0]->nameEn)->toBe('Plovdiv')
        ->and($cities[0]->postCode)->toBe('4000');

    Http::assertSent(fn (Request $r) => $r['clientKey'] === 'evropat-key' && $r['prefix'] === 'Плов' && $r['limit'] === 5);
});

it('turns an invalid key into an authentication error', function () {
    Http::fake([EVROPAT.'*' => jsonResponse('evropat/error-key.json')]);

    BgCouriers::driver('evropat')->cities('Русе');
})->throws(AuthenticationFailed::class);

it('lists streets and quarters of a destination', function () {
    Http::fake([EVROPAT.'getaddresses' => jsonResponse('evropat/addresses.json')]);

    $streets = BgCouriers::driver('evropat')->streets('273', 'вит');

    expect($streets[0]->type)->toBe(StreetType::Quarter)
        ->and($streets[1]->name)->toBe('бул. витоша')
        ->and($streets[1]->id)->toBe('133200');

    Http::assertSent(fn (Request $r) => $r['destinationID'] === 273 && $r['prefix'] === 'вит');
});

it('loads every office once and filters by destination', function () {
    Http::fake([EVROPAT.'getoffices' => jsonResponse('evropat/offices.json')]);

    $evropat = BgCouriers::driver('evropat');
    $offices = $evropat->offices('3792');

    expect($offices)->toHaveCount(1)
        ->and($offices[0]->workingHours['mon'])->toBe('09:00-18:00')
        ->and($evropat->offices())->toHaveCount(2);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['limit'] === -1);
});

it('quotes office to door with the EUR price and finds the sender city from its office', function () {
    Http::fake([
        EVROPAT.'getoffices' => jsonResponse('evropat/offices.json'),
        EVROPAT.'calculateprice' => jsonResponse('evropat/calculate.json'),
    ]);

    $quote = BgCouriers::driver('evropat')->quote(evropatDoorRequest());

    expect($quote->priceCents)->toBe(609)->and($quote->currency)->toBe('EUR')
        ->and($quote->hasBreakdown())->toBeFalse();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/calculateprice')
        && $r['fromDestID'] === 3792
        && $r['toDestID'] === 273
        && $r['deliveryType'] === 2
        && $r['payer'] === 2
        && $r['method'] === 2
        && $r['weight'] == 3.0
        && $r['parcelsCount'] === 2
        && $r['cashOnDelivery'] == 25.5
        && $r['insurance'] == 20);
});

it('reads the main price when it is already in EUR', function () {
    Http::fake([EVROPAT.'calculateprice' => jsonResponse('evropat/calculate-eur.json')]);

    $quote = BgCouriers::driver('evropat')->quote(addressRequest([
        'sender' => Party::atAddress('Test Sender', '0880000001', new Address('Пловдив', cityId: '3792', street: 'ул. Пример', streetNo: '1')),
    ]));

    expect($quote->priceCents)->toBe(645)
        ->and($quote->delivery?->amountCents)->toBe(500)
        ->and($quote->delivery?->vatPercent)->toBeNull()
        ->and($quote->codFee?->amountCents)->toBe(40)
        ->and($quote->insuranceFee?->amountCents)->toBe(10)
        ->and($quote->vatCents)->toBeNull();
});

it('creates a waybill with the building details and reads the extended answer', function () {
    Http::fake([
        EVROPAT.'getoffices' => jsonResponse('evropat/offices.json'),
        EVROPAT.'createshipment' => jsonResponse('evropat/create-extended.json'),
    ]);

    $shipment = BgCouriers::driver('evropat')->createShipment(evropatDoorRequest());

    expect($shipment->trackingNumber)->toBe('9100000000')
        ->and($shipment->price?->priceCents)->toBe(609);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/createshipment')
        && $r['senderDestID'] === 3792
        && $r['senderOfficeID'] === 605
        && $r['senderPhone'] === '+359880000001'
        && $r['recipientDestID'] === 273
        && $r['recipientAddressID'] === '133200'
        && $r['recipientAddressNumber'] === '1'
        && $r['recipientBuildingNumber'] === '5'
        && $r['recipientEntranceNumber'] === 'А'
        && $r['recipientFloorNumber'] === '3'
        && $r['recipientApartmentNumber'] === '12'
        && $r['recipientAddressAddition'] === 'звънец 12'
        && $r['deliveryType'] === 2
        && $r['paymentWay'] === 2
        && $r['parcelCount'] === 2
        && $r['shipmentValue'] == 20
        && $r['extendedResponse'] === true);
});

it('pays by invoice with a contract number', function () {
    config()->set('bg-couriers.couriers.evropat.client_number', 'C-100');
    Http::fake([
        EVROPAT.'getoffices' => jsonResponse('evropat/offices.json'),
        EVROPAT.'createshipment' => jsonResponse('evropat/create-standard.json'),
    ]);

    $shipment = BgCouriers::driver('evropat')->createShipment(officeToOfficeRequest('605', '107', ['payer' => Payer::Sender]));

    expect($shipment->trackingNumber)->toBe('9100000001');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/createshipment') && $r['paymentWay'] === 3 && $r['clientNumber'] === 'C-100' && $r['deliveryType'] === 1 && $r['recipientOfficeID'] === 107);
});

it('maps the error code to a field', function () {
    Http::fake([
        EVROPAT.'getoffices' => jsonResponse('evropat/offices.json'),
        EVROPAT.'createshipment' => jsonResponse('evropat/error-phone.json'),
    ]);

    try {
        BgCouriers::driver('evropat')->createShipment(evropatDoorRequest());
        test()->fail('Expected ValidationFailed');
    } catch (ValidationFailed $e) {
        expect($e->errors)->toHaveKey('recipientPhone')
            ->and($e->courierCode)->toBe('INVALID_RECIPIENT_PHONE');
    }
});

it('never retries a waybill', function () {
    Http::fake([
        EVROPAT.'getoffices' => jsonResponse('evropat/offices.json'),
        EVROPAT.'createshipment' => Http::response('', 500),
    ]);

    try {
        BgCouriers::driver('evropat')->createShipment(evropatDoorRequest());
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeTrue();
    }

    expect(collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/createshipment')))->toHaveCount(1);
});

it('prints many waybills in one PDF', function () {
    Http::fake([EVROPAT.'print*' => Http::response(fixtureText('speedy/label.pdf'), 200, ['Content-Type' => 'application/pdf'])]);

    $labels = BgCouriers::driver('evropat')->labels(['9100000000', '9100000001'], PaperSize::A6);

    expect($labels)->toHaveCount(1)->and($labels[0]->covers())->toBe(['9100000000', '9100000001']);

    Http::assertSent(fn (Request $r) => $r->method() === 'GET'
        && $r['barcodes'] === '["9100000000","9100000001"]'
        && $r['format'] === 'A6');
});

it('reports a print error', function () {
    Http::fake([EVROPAT.'print*' => jsonResponse('evropat/error-key.json')]);

    BgCouriers::driver('evropat')->label('9100000000');
})->throws(AuthenticationFailed::class);

it('tracks oldest first', function () {
    Http::fake([EVROPAT.'getshipmenthistory' => jsonResponse('evropat/history.json')]);

    $events = BgCouriers::driver('evropat')->track('9100000000');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([TrackingStatus::Created, TrackingStatus::Delivered])
        ->and($events[0]->description)->toBe('Създадена през интеграция');
});

it('cancels a waybill', function () {
    Http::fake([EVROPAT.'cancelshipment' => jsonResponse('evropat/cancel.json')]);

    BgCouriers::driver('evropat')->cancel('9100000000');

    Http::assertSent(fn (Request $r) => $r['shipmentBarcode'] === '9100000000');
});

it('requests a courier with the first waybill as template', function () {
    Http::fake([EVROPAT.'createcourierrequest' => jsonResponse('evropat/courier-request.json')]);

    $pickup = BgCouriers::driver('evropat')->requestPickup(new PickupRequest(
        date: new DateTimeImmutable('2027-01-05'),
        readyFrom: '13:00',
        readyUntil: '17:00',
        trackingNumbers: ['9100000000'],
        contact: Party::atOffice('Test Sender', '0880000001', '605'),
    ));

    expect($pickup->id)->toBe('1');

    Http::assertSent(fn (Request $r) => $r['pickupDate'] === '2027-01-05'
        && $r['pickupTimeFrom'] === '13:00'
        && $r['pickupTimeTo'] === '17:00'
        && $r['shipmentBarcode'] === '9100000000'
        && $r['phone'] === '+359880000001');
});
