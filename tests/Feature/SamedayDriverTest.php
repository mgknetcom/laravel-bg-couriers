<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const SAMEDAY = 'https://sameday-api-bg.demo.zitec.com/api/';

function samedayFake(array $routes): void
{
    Http::fake([SAMEDAY.'authenticate' => jsonResponse('sameday/auth.json')] + $routes);
}

it('supports every operation except streets and a separate pickup request', function () {
    $sameday = BgCouriers::driver('sameday');

    expect($sameday->capabilities())->toHaveCount(count(Capability::cases()) - 2)
        ->and($sameday->supports(Capability::Streets))->toBeFalse()
        ->and($sameday->limits()->pickupWithShipment)->toBeTrue();
});

it('explains that the AWB already books the collection', function () {
    BgCouriers::driver('sameday')->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05')));
})->throws(UnsupportedOperation::class, 'Creating the AWB already books the collection');

it('authenticates with headers and searches cities', function () {
    samedayFake([SAMEDAY.'geolocation/city*' => jsonResponse('sameday/cities.json')]);

    $cities = BgCouriers::driver('sameday')->cities('Русе', 5);

    expect($cities[0]->id)->toBe('2231')
        ->and($cities[0]->region)->toBe('Русе')
        ->and($cities[0]->postCode)->toBe('7000');

    Http::assertSent(fn (Request $r) => $r->url() === SAMEDAY.'authenticate'
        && $r->hasHeader('X-AUTH-USERNAME', 'sameday-user')
        && $r->hasHeader('X-AUTH-PASSWORD', 'sameday-secret'));
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), SAMEDAY.'geolocation/city?name=')
        && str_contains($r->url(), 'countPerPage=5')
        && $r->hasHeader('X-AUTH-TOKEN', 'fixture-token'));
});

it('uses the live host when sandbox is off', function () {
    config()->set('bg-couriers.couriers.sameday.sandbox', false);
    Http::fake([
        'api.sameday.bg/api/authenticate' => jsonResponse('sameday/auth.json'),
        'api.sameday.bg/api/geolocation/city*' => jsonResponse('sameday/cities.json'),
    ]);

    BgCouriers::driver('sameday')->cities('7000');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'postalCode=7000'));
});

it('reads all pages of ooh locations and splits PUDO and easybox', function () {
    samedayFake([SAMEDAY.'client/ooh-locations*' => Http::sequence()
        ->push(fixtureJson('sameday/ooh-page1.json'))
        ->push(fixtureJson('sameday/ooh-page2.json'))]);
    $sameday = BgCouriers::driver('sameday');

    $lockers = $sameday->lockers();
    $offices = $sameday->offices('Русе');

    expect($lockers)->toHaveCount(1)
        ->and($lockers[0]->id)->toBe('1001')
        ->and($lockers[0]->isLocker())->toBeTrue()
        ->and($lockers[0]->workingHours)->toBe(['mon' => '00:00-23:59', 'sun' => '00:00-23:59'])
        ->and($offices)->toHaveCount(1)
        ->and($offices[0]->id)->toBe('2002')
        ->and($offices[0]->workingHours)->toBe(['mon' => '09:00-19:00', 'sat' => '10:00-14:00'])
        ->and($sameday->offices('7000'))->toHaveCount(1)
        ->and($sameday->offices('Варна'))->toBe([]);

    Http::assertSentCount(3);
});

it('estimates the cost of a locker shipment', function () {
    samedayFake([SAMEDAY.'awb/estimate-cost' => jsonResponse('sameday/estimate.json')]);

    $quote = BgCouriers::driver('sameday')->quote(officeToOfficeRequest(overrides: [
        'receiver' => Party::atLocker('Test Receiver', '0880000002', '1001'),
    ]));

    expect($quote->priceCents)->toBe(490)
        ->and($quote->serviceCode)->toBe('15')
        ->and($quote->hasBreakdown())->toBeFalse();

    Http::assertSent(fn (Request $r) => $r->url() === SAMEDAY.'awb/estimate-cost'
        && $r->isForm()
        && $r['pickupPoint'] === '11'
        && $r['contactPerson'] === '22'
        && $r['service'] === '15'
        && $r['cashOnDelivery'] == 25.5
        && $r['insuredValue'] == 25.5
        && $r['awbPayment'] === 1
        && ! isset($r->data()['lockerLastMile']));
});

it('creates an AWB to a locker', function () {
    samedayFake([SAMEDAY.'awb' => jsonResponse('sameday/awb.json')]);

    $shipment = BgCouriers::driver('sameday')->createShipment(officeToOfficeRequest(overrides: [
        'receiver' => Party::atLocker('Test Receiver', '0880000002', '1001', 'r@example.test'),
    ]));

    expect($shipment->trackingNumber)->toBe('4EMGBG1234567')
        ->and($shipment->parcelIds)->toBe(['4EMGBG1234567001'])
        ->and($shipment->price?->priceCents)->toBe(490)
        ->and($shipment->labelUrl)->toContain('/api/awb/download/');

    Http::assertSent(fn (Request $r) => $r->url() === SAMEDAY.'awb'
        && $r['lockerLastMile'] === '1001'
        && $r['clientInternalReference'] === 'ORDER-1'
        && $r['awbRecipient']['name'] === 'Test Receiver'
        && $r['awbRecipient']['phoneNumber'] === '0880000002'
        && $r['awbRecipient']['email'] === 'r@example.test'
        && $r['parcels'][0]['weight'] == 1.5);
});

it('creates an AWB to a PUDO point and to an address', function () {
    samedayFake([SAMEDAY.'awb' => jsonResponse('sameday/awb.json')]);
    $sameday = BgCouriers::driver('sameday');

    $sameday->createShipment(officeToOfficeRequest(overrides: ['receiver' => Party::atOffice('R', '0880000002', '2002')]));
    $sameday->createShipment(addressRequest(['receiver' => Party::atAddress('R', '0880000002', new Address('Русе', '7000', 'ул. Борисова', '10', region: 'Русе'))]));

    Http::assertSent(fn (Request $r) => ($r->data()['oohLastMile'] ?? null) === '2002' && $r['service'] === '16');
    Http::assertSent(fn (Request $r) => ($r->data()['service'] ?? null) === '7'
        && $r['awbRecipient']['cityString'] === 'Русе'
        && $r['awbRecipient']['countyString'] === 'Русе'
        && $r['awbRecipient']['address'] === 'ул. Борисова 10'
        && $r['awbRecipient']['postalCode'] === '7000'
        && $r['parcels'][0] == ['weight' => 2.0, 'width' => 30, 'length' => 10, 'height' => 20]);
});

it('needs the pickup point id', function () {
    config()->set('bg-couriers.couriers.sameday.pickup_point_id', null);
    samedayFake([]);

    BgCouriers::driver('sameday')->createShipment(addressRequest());
})->throws(MissingConfiguration::class, 'pickup_point_id');

it('downloads the label', function () {
    samedayFake([SAMEDAY.'awb/download/4EMGBG1234567/A6' => Http::response(fixtureText('sameday/label.pdf'), 200, ['Content-Type' => 'application/pdf'])]);

    expect(BgCouriers::driver('sameday')->label('4EMGBG1234567')->isPdf())->toBeTrue();
});

it('tracks an AWB oldest first', function () {
    samedayFake([SAMEDAY.'client/awb/4EMGBG1234567/status' => jsonResponse('sameday/status.json')]);

    $events = BgCouriers::driver('sameday')->track('4EMGBG1234567');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([
        TrackingStatus::Created,
        TrackingStatus::InTransit,
        TrackingStatus::OutForDelivery,
        TrackingStatus::Delivered,
    ])
        ->and($events[3]->description)->toBe('Пратката е доставена')
        ->and($events[3]->code)->toBe('9')
        ->and($events[1]->location)->toBe('София хъб');
});

it('cancels an AWB', function () {
    samedayFake([SAMEDAY.'awb/4EMGBG1234567' => Http::response(null, 204)]);

    BgCouriers::driver('sameday')->cancel('4EMGBG1234567');

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === SAMEDAY.'awb/4EMGBG1234567');
});

it('flattens form errors into field paths and hides phone numbers', function () {
    samedayFake([SAMEDAY.'awb' => jsonResponse('sameday/error-validation.json', 400)]);

    try {
        BgCouriers::driver('sameday')->createShipment(addressRequest());
        $this->fail('Expected ValidationFailed');
    } catch (ValidationFailed $e) {
        expect(array_keys($e->errors))->toBe(['awbRecipient.phoneNumber', 'service'])
            ->and($e->errors['awbRecipient.phoneNumber'])->not->toContain('0880000002')
            ->and($e->getMessage())->toContain('Validation Failed')
            ->and($e->getMessage())->not->toContain('0880000002');
    }
});

it('logs in again when the token expired', function () {
    Http::fake([
        SAMEDAY.'authenticate' => Http::sequence()
            ->push(['token' => 'old', 'expire_at' => '2099-01-01 00:00'])
            ->push(['token' => 'new', 'expire_at' => '2099-01-01 00:00']),
        SAMEDAY.'geolocation/city*' => Http::sequence()
            ->push(['message' => 'Expired token'], 401)
            ->push(fixtureJson('sameday/cities.json')),
    ]);

    expect(BgCouriers::driver('sameday')->cities('Русе'))->toHaveCount(1);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'city') && $r->hasHeader('X-AUTH-TOKEN', 'new'));
});

it('fails clearly on wrong credentials', function () {
    Http::fake([SAMEDAY.'authenticate' => Http::response(['code' => 401, 'message' => 'Bad credentials'], 401)]);

    BgCouriers::driver('sameday')->cities('Русе');
})->throws(AuthenticationFailed::class);
