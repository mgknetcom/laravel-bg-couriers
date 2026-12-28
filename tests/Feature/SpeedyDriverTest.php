<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const SPEEDY = 'https://api.speedy.bg/v1/';

function sentWithCredentials(Request $r): bool
{
    return $r['userName'] === 'speedy-user' && $r['password'] === 'speedy-secret' && $r['language'] === 'BG';
}

it('supports every common operation', function () {
    expect(BgCouriers::driver('speedy')->capabilities())->toHaveCount(count(Capability::cases()));
});

it('needs credentials', function () {
    config()->set('bg-couriers.couriers.speedy.password', null);

    BgCouriers::driver('speedy')->cities('Русе');
})->throws(MissingConfiguration::class, 'speedy.password');

it('finds sites by name and by post code', function () {
    Http::fake([SPEEDY.'location/site' => jsonResponse('speedy/sites.json')]);
    $speedy = BgCouriers::driver('speedy');

    $cities = $speedy->cities('Русе');
    $speedy->cities('7000');

    expect($cities)->toHaveCount(1)
        ->and($cities[0]->id)->toBe('63427')
        ->and($cities[0]->name)->toBe('РУСЕ')
        ->and($cities[0]->postCode)->toBe('7000')
        ->and($cities[0]->municipality)->toBe('РУСЕ')
        ->and($cities[0]->raw['servingDays'])->toBe('1111110');

    Http::assertSent(fn (Request $r) => sentWithCredentials($r) && $r['countryId'] === 100 && ($r->data()['name'] ?? null) === 'Русе');
    Http::assertSent(fn (Request $r) => ($r->data()['postCode'] ?? null) === '7000' && ! isset($r->data()['name']));
});

it('splits offices and APT lockers and caches per city', function () {
    Http::fake([SPEEDY.'location/office' => jsonResponse('speedy/offices.json')]);
    $speedy = BgCouriers::driver('speedy');

    $offices = $speedy->offices('63427');
    $lockers = $speedy->lockers('63427');

    expect($offices)->toHaveCount(1)
        ->and($offices[0]->id)->toBe('700')
        ->and($offices[0]->cityName)->toBe('РУСЕ')
        ->and($offices[0]->latitude)->toBe(43.8486)
        ->and($offices[0]->longitude)->toBe(25.9708)
        ->and($offices[0]->workingHours)->toBe([
            'mon' => '09:00-18:00', 'tue' => '09:00-18:00', 'wed' => '09:00-18:00',
            'thu' => '09:00-18:00', 'fri' => '09:00-18:00', 'sat' => '09:00-13:00',
        ])
        ->and($lockers)->toHaveCount(1)
        ->and($lockers[0]->id)->toBe('7015')
        ->and($lockers[0]->isLocker())->toBeTrue()
        ->and($lockers[0]->workingHours['sun'])->toBe('00:00-23:59');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r['countryId'] === 100 && ! isset($r['siteId']));
    expect(BgCouriers::driver('speedy')->offices('1'))->toBe([]);
});

it('calculates a price for office delivery with cash on delivery', function () {
    Http::fake([SPEEDY.'calculate' => jsonResponse('speedy/calculate.json')]);

    $quote = BgCouriers::driver('speedy')->quote(officeToOfficeRequest('700', '7015', ['payer' => Payer::Receiver]));

    expect($quote->priceCents)->toBe(552)
        ->and($quote->currency)->toBe('EUR')
        ->and($quote->serviceCode)->toBe('505')
        ->and($quote->expectedDelivery)->toBe('2026-12-30')
        ->and($quote->delivery?->amountCents)->toBe(400)
        ->and($quote->delivery?->vatPercent)->toBe(20.0)
        ->and($quote->delivery?->withVatCents())->toBe(480)
        ->and($quote->codFee?->amountCents)->toBe(50)
        ->and($quote->codFee?->withVatCents())->toBe(60)
        ->and($quote->insuranceFee?->amountCents)->toBe(10)
        ->and($quote->insuranceFee?->withVatCents())->toBe(12)
        ->and($quote->vatCents)->toBe(92);

    Http::assertSent(fn (Request $r) => sentWithCredentials($r)
        && $r['sender'] === ['dropoffOfficeId' => 700]
        && $r['recipient'] === ['privatePerson' => true, 'pickupOfficeId' => 7015]
        && $r['service']['serviceIds'] === [505]
        && $r['service']['additionalServices']['cod'] === ['amount' => 25.5, 'currencyCode' => 'EUR']
        && $r['service']['additionalServices']['declaredValue'] === ['amount' => 25.5]
        && $r['content'] === ['parcelsCount' => 1, 'totalWeight' => 1.5]
        && $r['payment'] === ['courierServicePayer' => 'RECIPIENT']);
});

it('keeps a zero VAT rate and leaves parts without details null', function () {
    $answer = fixtureJson('speedy/calculate.json');
    $answer['calculations'][0]['price']['details'] = [
        'net' => ['amount' => 4.6, 'vatPercent' => 0.0],
        'codPremium' => ['vatPercent' => 0.2],
    ];
    $answer['calculations'][0]['price']['vat'] = 0;
    Http::fake([SPEEDY.'calculate' => Http::response($answer)]);

    $quote = BgCouriers::driver('speedy')->quote(officeToOfficeRequest('700', '7015'));

    expect($quote->delivery?->amountCents)->toBe(460)
        ->and($quote->delivery?->vatPercent)->toBe(0.0)
        ->and($quote->delivery?->withVatCents())->toBe(460)
        ->and($quote->codFee)->toBeNull()
        ->and($quote->insuranceFee)->toBeNull()
        ->and($quote->vatCents)->toBe(0);
});

it('has no VAT rate on a detail without one and no VAT without the field', function () {
    $answer = fixtureJson('speedy/calculate.json');
    $answer['calculations'][0]['price']['details'] = ['net' => ['amount' => 4.6]];
    unset($answer['calculations'][0]['price']['vat']);
    Http::fake([SPEEDY.'calculate' => Http::response($answer)]);

    $quote = BgCouriers::driver('speedy')->quote(officeToOfficeRequest('700', '7015'));

    expect($quote->delivery?->vatPercent)->toBeNull()
        ->and($quote->vatCents)->toBeNull();
});

it('uses the address location for door delivery quotes', function () {
    Http::fake([SPEEDY.'calculate' => jsonResponse('speedy/calculate.json')]);

    BgCouriers::driver('speedy')->quote(addressRequest(['serviceCode' => '412']));

    Http::assertSent(fn (Request $r) => $r['recipient'] === ['privatePerson' => true, 'addressLocation' => ['countryId' => 100, 'siteId' => 35]]
        && $r['service']['serviceIds'] === [412]
        && ! isset($r['service']['additionalServices']));
});

it('reports a calculation error with the field path', function () {
    Http::fake([SPEEDY.'calculate' => jsonResponse('speedy/calculate-error.json')]);

    try {
        BgCouriers::driver('speedy')->quote(officeToOfficeRequest('700', '7015'));
        $this->fail('Expected ValidationFailed');
    } catch (ValidationFailed $e) {
        expect($e->errors)->toBe(['$.service.additionalServices.cod.amount' => 'Наложеният платеж надвишава позволената сума'])
            ->and($e->courierCode)->toBe('410');
    }
});

it('creates a shipment to an address', function () {
    Http::fake([SPEEDY.'shipment' => jsonResponse('speedy/shipment.json')]);

    $shipment = BgCouriers::driver('speedy')->createShipment(addressRequest(['reference' => 'ORDER-7']));

    expect($shipment->trackingNumber)->toBe('61234567890')
        ->and($shipment->parcelIds)->toBe(['61234567890'])
        ->and($shipment->price?->priceCents)->toBe(552)
        ->and($shipment->price?->vatCents)->toBe(92)
        ->and($shipment->price?->delivery?->amountCents)->toBe(400);

    Http::assertSent(function (Request $r) {
        return sentWithCredentials($r)
            && $r['sender'] === [
                'phone1' => ['number' => '0880000001'],
                'privatePerson' => true,
                'clientName' => 'Test Sender',
                'dropoffOfficeId' => 9035,
            ]
            && $r['recipient']['address'] === [
                'countryId' => 100,
                'siteId' => 35,
                'streetName' => 'ул. Александровска',
                'streetNo' => '1',
                'floorNo' => '2',
            ]
            && $r['content']['parcels'] === [['seqNo' => 1, 'weight' => 2.0, 'size' => ['width' => 30, 'height' => 20, 'depth' => 10]]]
            && $r['content']['package'] === 'BOX'
            && $r['ref1'] === 'ORDER-7'
            && $r['payment'] === ['courierServicePayer' => 'RECIPIENT'];
    });
});

it('sends the contract client id as sender when configured', function () {
    config()->set('bg-couriers.couriers.speedy.client_id', '123456');
    Http::fake([SPEEDY.'shipment' => jsonResponse('speedy/shipment.json')]);

    BgCouriers::driver('speedy')->createShipment(officeToOfficeRequest('700', '7015', [
        'receiver' => new Party('Test Receiver', '0880000002', companyName: 'Firma OOD', officeId: '7015'),
        'parcels' => [new Parcel(1), new Parcel(2)],
        'payer' => Payer::Sender,
    ]));

    Http::assertSent(fn (Request $r) => $r['sender'] === ['clientId' => 123456, 'phone1' => ['number' => '0880000001'], 'dropoffOfficeId' => 700]
        && $r['recipient']['privatePerson'] === false
        && $r['recipient']['clientName'] === 'Firma OOD'
        && $r['recipient']['contactName'] === 'Test Receiver'
        && count($r['content']['parcels']) === 2
        && $r['payment'] === ['courierServicePayer' => 'SENDER']);
});

it('downloads a pdf label', function () {
    Http::fake([SPEEDY.'print' => Http::response(fixtureText('speedy/label.pdf'), 200, ['Content-Type' => 'application/pdf'])]);

    $label = BgCouriers::driver('speedy')->label('61234567890');

    expect($label->isPdf())->toBeTrue();
    Http::assertSent(fn (Request $r) => $r['paperSize'] === 'A6' && $r['parcels'] === [['parcel' => ['id' => '61234567890']]]);
});

it('turns a json answer from print into an error', function () {
    Http::fake([SPEEDY.'print' => jsonResponse('speedy/error-validation.json')]);

    BgCouriers::driver('speedy')->label('1');
})->throws(ValidationFailed::class, 'Невалидно населено място');

it('maps tracking operation codes', function () {
    Http::fake([SPEEDY.'track' => jsonResponse('speedy/track.json')]);

    $events = BgCouriers::driver('speedy')->track('61234567890');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([
        TrackingStatus::Created,
        TrackingStatus::InTransit,
        TrackingStatus::AtOffice,
        TrackingStatus::Delivered,
    ])
        ->and($events[3]->code)->toBe('-14')
        ->and($events[3]->location)->toBe('СОФИЯ')
        ->and($events[3]->occurredAt?->toIso8601String())->toBe('2026-12-30T15:20:00+02:00');
});

it('cancels a shipment', function () {
    Http::fake([SPEEDY.'shipment/cancel' => jsonResponse('speedy/cancel.json')]);

    BgCouriers::driver('speedy')->cancel('61234567890');

    Http::assertSent(fn (Request $r) => $r['shipmentId'] === '61234567890' && $r['comment'] !== '');
});

it('maps errors that come with HTTP 200', function () {
    Http::fake([SPEEDY.'*' => jsonResponse('speedy/error-validation.json')]);

    BgCouriers::driver('speedy')->createShipment(addressRequest());
})->throws(ValidationFailed::class);

it('detects wrong credentials', function () {
    Http::fake([SPEEDY.'*' => jsonResponse('speedy/error-auth.json')]);

    BgCouriers::driver('speedy')->cities('Русе');
})->throws(AuthenticationFailed::class);

it('retries 5xx and reports the courier as unavailable', function () {
    Http::fake([SPEEDY.'*' => Http::response('', 503)]);

    expect(fn () => BgCouriers::driver('speedy')->track('1'))->toThrow(CourierUnavailable::class);
    Http::assertSentCount(3);
});

it('never puts the password in exception messages', function () {
    Http::fake([SPEEDY.'*' => Http::response(['error' => ['message' => 'Bad request for speedy-secret 0888123456', 'code' => 1]])]);

    try {
        BgCouriers::driver('speedy')->track('1');
    } catch (ValidationFailed $e) {
        expect($e->getMessage())->not->toContain('0888123456');

        return;
    }

    $this->fail('Expected ValidationFailed');
});
