<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const EXO = 'https://system.expressone.bg/api/web/1/';

/**
 * @param  array<string, mixed>  $routes
 */
function exoFake(array $routes = []): void
{
    Http::fake([
        EXO.'authorize' => jsonResponse('expressone/authorize.json'),
        EXO.'accesstoken' => jsonResponse('expressone/accesstoken.json'),
    ] + $routes);
}

function exoRequest(array $overrides = []): ShipmentRequest
{
    return addressRequest([
        'receiver' => Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'София',
            postCode: '1000',
            street: 'ЧЕРКОВНА',
            streetNo: '33А',
            entrance: 'А',
            floor: '4',
            apartment: '45',
            note: 'звънец 45',
            cityId: '68134',
            streetId: '3268',
        ), 'receiver@example.test'),
        'parcels' => [new Parcel(1.5), new Parcel(2.0)],
        'codAmountCents' => 2550,
        'declaredValueCents' => 2000,
        'payer' => Payer::Receiver,
        ...$overrides,
    ]);
}

beforeEach(function () {
    config()->set('bg-couriers.couriers.expressone.username', 'exo-user');
    config()->set('bg-couriers.couriers.expressone.password', 'exo-secret');
});

it('supports every operation', function () {
    expect(BgCouriers::driver('expressone')->capabilities())->toHaveCount(count(Capability::cases()));
});

it('logs in with two steps and sends the access token', function () {
    exoFake([EXO.'list-city' => jsonResponse('expressone/cities.json')]);

    $cities = BgCouriers::driver('expressone')->cities('софия');

    expect(array_map(fn ($c) => $c->name, $cities))->toBe(['СОФИЯ', 'СОФИЯНЦИ'])
        ->and($cities[0]->id)->toBe('68134')
        ->and($cities[0]->postCode)->toBe('1000');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/authorize') && $r['username'] === 'exo-user' && $r['password'] === 'exo-secret');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/accesstoken') && $r['authorization_code'] === 'eb9155aaea82d968046b01d3b9ae075f');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/list-city')
        && $r->header('X-Access-Token') === ['74191f2b7fb6da7e60be2d5bee345a8b']
        && $r['country_id'] === 100);
});

it('needs a username', function () {
    config()->set('bg-couriers.couriers.expressone.username', null);

    BgCouriers::driver('expressone')->cities('София');
})->throws(MissingConfiguration::class);

it('logs in again once when the token is refused', function () {
    Http::fake([
        EXO.'authorize' => jsonResponse('expressone/authorize.json'),
        EXO.'accesstoken' => jsonResponse('expressone/accesstoken.json'),
        EXO.'list-city' => Http::sequence()
            ->push(fixtureText('expressone/error-token.json'), 200, ['Content-Type' => 'application/json'])
            ->push(fixtureText('expressone/cities.json'), 200, ['Content-Type' => 'application/json']),
    ]);

    expect(BgCouriers::driver('expressone')->cities('Русе'))->toHaveCount(1);
    Http::assertSentCount(6);
});

it('reports a refused token that stays refused', function () {
    exoFake([EXO.'list-city' => jsonResponse('expressone/error-token.json')]);

    BgCouriers::driver('expressone')->cities('Русе');
})->throws(AuthenticationFailed::class);

it('lists streets and quarters of a city', function () {
    exoFake([EXO.'list-street' => jsonResponse('expressone/streets.json')]);

    $exo = BgCouriers::driver('expressone');
    $streets = $exo->streets('68134', 'черк');
    $quarters = $exo->streets('68134', 'младост');

    expect($streets[0]->name)->toBe('ул. ЧЕРКОВНА')
        ->and($streets[0]->id)->toBe('3268')
        ->and($quarters[0]->type)->toBe(StreetType::Quarter);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/list-street') && $r['city_id'] === 68134);
});

it('splits offices and EXOBOX lockers and maps the hours', function () {
    exoFake([EXO.'list-office' => jsonResponse('expressone/offices.json')]);

    $exo = BgCouriers::driver('expressone');
    $offices = $exo->offices('68134');
    $lockers = $exo->lockers();

    expect($offices)->toHaveCount(1)
        ->and($offices[0]->id)->toBe('101')
        ->and($offices[0]->workingHours['mon'])->toBe('09:00-18:00')
        ->and($offices[0]->workingHours['sat'])->toBe('10:00-14:00')
        ->and($offices[0]->workingHours)->not->toHaveKey('sun')
        ->and($lockers)->toHaveCount(1)
        ->and($lockers[0]->isLocker())->toBeTrue()
        ->and($exo->offices())->toHaveCount(2);
});

it('quotes by destination city, weight, cash on delivery and insurance', function () {
    exoFake([EXO.'calculate-bol' => jsonResponse('expressone/calculate.json')]);

    $quote = BgCouriers::driver('expressone')->quote(exoRequest());

    expect($quote->priceCents)->toBe(432)->and($quote->currency)->toBe('EUR')
        ->and($quote->delivery?->amountCents)->toBe(350)
        ->and($quote->delivery?->vatPercent)->toBeNull()
        ->and($quote->insuranceFee?->amountCents)->toBe(10)
        ->and($quote->vatCents)->toBe(72)
        ->and($quote->codFee)->toBeNull();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/calculate-bol')
        && $r['RECEIVER_CITY_ID'] === 68134
        && $r['WEIGHT'] == 3.5
        && $r['COD'] == 25.5
        && $r['INSURANCE'] == 20);
});

it('leaves the parts null when the calculation does not list them', function () {
    exoFake([EXO.'calculate-bol' => Http::response(['status' => 0, 'message' => '', 'data' => ['TOTAL' => '4.32']])]);

    $quote = BgCouriers::driver('expressone')->quote(exoRequest());

    expect($quote->priceCents)->toBe(432)->and($quote->hasBreakdown())->toBeFalse();
});

it('finds the city of an office for a quote', function () {
    exoFake([
        EXO.'list-office' => jsonResponse('expressone/offices.json'),
        EXO.'calculate-bol' => jsonResponse('expressone/calculate.json'),
    ]);

    BgCouriers::driver('expressone')->quote(officeToOfficeRequest('101', '5001'));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/calculate-bol') && $r['RECEIVER_CITY_ID'] === 68134);
});

it('creates a bill of lading to an address from the street list', function () {
    exoFake([EXO.'create-bol' => jsonResponse('expressone/create-bol.json')]);

    $shipment = BgCouriers::driver('expressone')->createShipment(exoRequest());

    expect($shipment->trackingNumber)->toBe('15749394')
        ->and($shipment->price?->priceCents)->toBe(432);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/create-bol')
        && $r['RECEIVER_NAME'] === 'Test Receiver'
        && $r['RECEIVER_PHONE'] === '0880000002'
        && $r['RECEIVER_CITY_ID'] === 68134
        && $r['RECEIVER_STREET_ID'] === 3268
        && $r['RECEIVER_STREET_TYPE'] === 1
        && $r['RECEIVER_STREET_NO'] === '33А'
        && $r['RECEIVER_ENTRANCE'] === 'А'
        && $r['RECEIVER_FLOOR'] === '4'
        && $r['RECEIVER_APARTMENT'] === '45'
        && $r['RECEIVER_ADDITIONAL_INFO'] === 'звънец 45'
        && $r['PACK_COUNT'] === 2
        && $r['WEIGHT'] == 3.5
        && $r['COD'] == 25.5
        && $r['PAYER'] === 1
        && ! isset($r['TAKE_OFFICE_ID']));
});

it('sends the whole address as text when the street is not from the list', function () {
    exoFake([EXO.'create-bol' => jsonResponse('expressone/create-bol.json')]);

    BgCouriers::driver('expressone')->createShipment(addressRequest());

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/create-bol')
        && $r['RECEIVER_ADDITIONAL_INFO'] === 'ул. Александровска 1 ет. 2'
        && ! isset($r['RECEIVER_STREET_ID']));
});

it('creates a bill of lading to an EXOBOX locker', function () {
    exoFake([EXO.'create-bol' => jsonResponse('expressone/create-bol.json')]);

    BgCouriers::driver('expressone')->createShipment(officeToOfficeRequest('101', '5001'));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/create-bol') && $r['TAKE_OFFICE_ID'] === 5001 && ! isset($r['RECEIVER_CITY_ID']));
});

it('never retries a bill of lading', function () {
    exoFake([EXO.'create-bol' => Http::response('', 502)]);

    try {
        BgCouriers::driver('expressone')->createShipment(exoRequest());
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeTrue();
    }

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/create-bol'));
    expect(collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/create-bol')))->toHaveCount(1);
});

it('turns a message without data into a validation error', function () {
    exoFake([EXO.'create-bol' => jsonResponse('expressone/error-validation.json')]);

    BgCouriers::driver('expressone')->createShipment(exoRequest());
})->throws(ValidationFailed::class, 'invalid phone number');

it('decodes the base64 label and asks for the format of the paper size', function () {
    exoFake([EXO.'print-bol' => jsonResponse('expressone/print-bol.json')]);

    $label = BgCouriers::driver('expressone')->label('15749394', PaperSize::A6);

    expect($label->isPdf())->toBeTrue();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/print-bol') && $r['bol_id'] === '15749394' && $r['pdfformat'] === 2);
});

it('tracks oldest first with normalised statuses', function () {
    exoFake([EXO.'track-bol' => jsonResponse('expressone/track-bol.json')]);

    $events = BgCouriers::driver('expressone')->track('15749394');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([TrackingStatus::Created, TrackingStatus::OutForDelivery, TrackingStatus::Delivered])
        ->and($events[2]->location)->toBe('СОФИЯ ЦЕНТЪР')
        ->and($events[2]->code)->toBe('7');
});

it('cancels a bill of lading', function () {
    exoFake([EXO.'cancel-bol' => jsonResponse('expressone/cancel-bol.json')]);

    BgCouriers::driver('expressone')->cancel('15749394');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/cancel-bol') && $r['bol_id'] === '15749394');
});

it('requests a courier', function () {
    exoFake([EXO.'request-courier' => jsonResponse('expressone/request-courier.json')]);

    $pickup = BgCouriers::driver('expressone')->requestPickup(new PickupRequest(
        date: new DateTimeImmutable('2027-01-05'),
        readyFrom: '13:00',
        readyUntil: '17:00',
        trackingNumbers: ['15749394'],
        weightKg: 3.5,
    ));

    expect($pickup->id)->toBe('88001');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/request-courier')
        && $r['count'] === 1
        && $r['weight'] == 3.5
        && $r['readiness'] === '13:00-17:00');
});
