<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const ECONT = 'https://demo.econt.com/ee/services/';

it('supports every common operation', function () {
    $econt = BgCouriers::driver('econt');

    expect($econt->name())->toBe('econt')
        ->and($econt->capabilities())->toHaveCount(count(Capability::cases()))
        ->and($econt->supports(Capability::Lockers))->toBeTrue();
});

it('uses the live host when sandbox is off', function () {
    config()->set('bg-couriers.couriers.econt.sandbox', false);
    Http::fake(['ee.econt.com/services/*' => jsonResponse('econt/cities.json')]);

    BgCouriers::driver('econt')->cities('Русе');

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://ee.econt.com/services/Nomenclatures/'));
});

it('searches cities with exact matches first and sends basic auth', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/cities.json')]);

    $cities = BgCouriers::driver('econt')->cities('Со');

    expect(array_map(fn ($c) => $c->name.' '.$c->postCode, $cities))->toBe(['Созопол 8130', 'Сопот 4330', 'Сопот 5571', 'София 1000'])
        ->and($cities[3]->id)->toBe('41')
        ->and($cities[3]->nameEn)->toBe('Sofia')
        ->and($cities[3]->region)->toBe('София')
        ->and($cities[3]->raw)->toHaveKey('zoneName')
        ->and($cities[3]->raw)->not->toHaveKey('servingOffices');

    Http::assertSent(fn (Request $r) => $r->url() === ECONT.'Nomenclatures/NomenclaturesService.getCities.json'
        && $r->method() === 'POST'
        && $r['countryCode'] === 'BGR'
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('econt-user:econt-secret')));
});

it('finds a city by post code and caches the list', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/cities.json')]);
    $econt = BgCouriers::driver('econt');

    expect($econt->cities('7000')[0]->name)->toBe('Русе')
        ->and($econt->cities('Varna')[0]->name)->toBe('Варна')
        ->and($econt->cities('   '))->toBe([]);

    Http::assertSentCount(1);
});

it('skips the cache when disabled', function () {
    config()->set('bg-couriers.cache.enabled', false);
    Http::fake([ECONT.'*' => jsonResponse('econt/cities.json')]);

    BgCouriers::driver('econt')->cities('Русе');
    BgCouriers::driver('econt')->cities('Русе');

    Http::assertSentCount(2);
});

it('lists offices and lockers separately with hours and coordinates', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/offices.json')]);
    $econt = BgCouriers::driver('econt');

    $offices = $econt->offices('41');
    $lockers = $econt->lockers();

    expect($offices)->toHaveCount(2)
        ->and($offices[0]->type)->toBe(OfficeType::Office)
        ->and($offices[0]->id)->toBe('1127')
        ->and($offices[0]->cityId)->toBe('41')
        ->and($offices[0]->cityName)->toBe('София')
        ->and($offices[0]->latitude)->toBeFloat()
        ->and($offices[0]->workingHours)->toHaveKeys(['mon', 'fri', 'sat'])
        ->and($offices[0]->workingHours['mon'])->toMatch('/^\d\d:\d\d-\d\d:\d\d$/')
        ->and($lockers)->toHaveCount(1)
        ->and($lockers[0]->id)->toBe('9999')
        ->and($lockers[0]->isLocker())->toBeTrue()
        ->and($econt->offices())->toHaveCount(4);

    Http::assertSentCount(1);
});

it('calculates a price in cents', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/calculate.json')]);

    $quote = BgCouriers::driver('econt')->quote(officeToOfficeRequest());

    expect($quote->priceCents)->toBe(421)
        ->and($quote->currency)->toBe('EUR')
        ->and($quote->courier)->toBe('econt')
        ->and($quote->expectedDelivery)->toMatch('/^\d{4}-\d\d-\d\d$/')
        ->and($quote->raw['services'])->toHaveCount(3)
        ->and($quote->delivery?->amountCents)->toBe(378)
        ->and($quote->delivery?->vatPercent)->toBeNull()
        ->and($quote->insuranceFee?->amountCents)->toBe(4)
        ->and($quote->codFee?->amountCents)->toBe(39)
        ->and($quote->vatCents)->toBeNull();

    Http::assertSent(function (Request $r) {
        $label = $r['label'];

        return $r->url() === ECONT.'Shipments/LabelService.createLabel.json'
            && $r['mode'] === 'calculate'
            && $label['senderOfficeCode'] === '9035'
            && $label['receiverOfficeCode'] === '1127'
            && $label['senderClient'] === ['name' => 'Test Sender', 'phones' => ['0880000001']]
            && $label['receiverClient']['email'] === 'receiver@example.test'
            && $label['weight'] == 1.5
            && $label['packCount'] === 1
            && $label['services']['cdAmount'] == 25.5
            && $label['services']['cdType'] === 'get'
            && $label['services']['cdCurrency'] === 'EUR'
            && $label['services']['declaredValueAmount'] == 25.5
            && $label['paymentSenderMethod'] === 'cash'
            && $label['orderNumber'] === 'ORDER-1';
    });
});

it('sums service lines of one type and leaves missing parts null', function () {
    $answer = fixtureJson('econt/calculate.json');
    $answer['label']['totalPrice'] = 6.0;
    $answer['label']['services'] = [
        ['type' => 'C', 'price' => 3.0, 'currency' => 'EUR'],
        ['type' => 'C', 'price' => 2.5, 'currency' => 'EUR'],
        ['type' => 'CD', 'price' => 0.5, 'currency' => 'BGN'],
        ['type' => 'DC', 'price' => 0.5],
    ];
    Http::fake([ECONT.'*' => Http::response($answer)]);

    $quote = BgCouriers::driver('econt')->quote(officeToOfficeRequest());

    expect($quote->delivery?->amountCents)->toBe(550)
        ->and($quote->codFee)->toBeNull()
        ->and($quote->insuranceFee)->toBeNull()
        ->and($quote->hasBreakdown())->toBeTrue();
});

it('has no breakdown when the answer lists no services', function () {
    $answer = fixtureJson('econt/calculate.json');
    unset($answer['label']['services']);
    Http::fake([ECONT.'*' => Http::response($answer)]);

    expect(BgCouriers::driver('econt')->quote(officeToOfficeRequest())->hasBreakdown())->toBeFalse();
});

it('sends a door address and lets the receiver pay', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/calculate.json')]);

    BgCouriers::driver('econt')->quote(addressRequest(['options' => ['shipmentType' => 'document']]));

    Http::assertSent(function (Request $r) {
        $label = $r['label'];

        return $label['receiverAddress'] === [
            'city' => ['id' => 35],
            'street' => 'ул. Александровска',
            'num' => '1',
            'other' => 'ет. 2',
        ]
            && $label['paymentReceiverMethod'] === 'cash'
            && ! isset($label['paymentSenderMethod'])
            && ! isset($label['services'])
            && $label['shipmentDimensionsL'] === 10
            && $label['shipmentType'] === 'document';
    });
});

it('creates a shipment', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/create.json')]);

    $shipment = BgCouriers::driver('econt')->createShipment(officeToOfficeRequest());

    expect($shipment->trackingNumber)->toBe('1051604705784')
        ->and($shipment->parcelIds)->toBe(['1051604705784'])
        ->and($shipment->labelUrl)->toStartWith('http://demo.econt.com/ee/api_export.php')
        ->and($shipment->price?->priceCents)->toBe(421)
        ->and($shipment->raw)->toHaveKey('label');

    Http::assertSent(fn (Request $r) => $r['mode'] === 'create');
});

it('downloads the label pdf', function () {
    Http::fake([
        ECONT.'Shipments/ShipmentService.getShipmentStatuses.json' => jsonResponse('econt/status.json'),
        'demo.econt.com/ee/api_export.php*' => Http::response(fixtureText('econt/label.pdf'), 200, ['Content-Type' => 'application/pdf']),
    ]);

    $label = BgCouriers::driver('econt')->label('1051604705784');

    expect($label->isPdf())->toBeTrue()
        ->and($label->mimeType)->toBe('application/pdf')
        ->and($label->trackingNumber)->toBe('1051604705784');
});

it('tracks a shipment oldest event first', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/status-delivered.json')]);

    $events = BgCouriers::driver('econt')->track('1051604705784');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([
        TrackingStatus::Created,
        TrackingStatus::InTransit,
        TrackingStatus::Delivered,
    ])
        ->and($events[0]->description)->toBe('Очаква предаване към Еконт')
        ->and($events[0]->code)->toBe('prepared')
        ->and($events[0]->occurredAt?->getTimezone()->getName())->toBe('Europe/Sofia')
        ->and($events[2]->location)->toBe('София Хаджи Димитър')
        ->and($events[2]->status->isFinal())->toBeTrue();

    Http::assertSent(fn (Request $r) => $r['shipmentNumbers'] === ['1051604705784']);
});

it('cancels a shipment', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/delete.json')]);

    BgCouriers::driver('econt')->cancel('1051604705784');

    Http::assertSent(fn (Request $r) => $r->url() === ECONT.'Shipments/LabelService.deleteLabels.json'
        && $r['shipmentNumbers'] === ['1051604705784']);
});

it('reports a cancel that Econt refused', function () {
    Http::fake([ECONT.'*' => Http::response(['results' => [[
        'shipmentNum' => '1',
        'error' => ['type' => 'ExInvalidParam', 'message' => 'Пратката е приета и не може да се изтрие.', 'innerErrors' => []],
    ]]])]);

    BgCouriers::driver('econt')->cancel('1');
})->throws(ValidationFailed::class, 'не може да се изтрие');

it('turns nested Econt errors into field messages and does not retry them', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/error-validation.json', 517)]);

    try {
        BgCouriers::driver('econt')->createShipment(officeToOfficeRequest());
        $this->fail('Expected ValidationFailed');
    } catch (ValidationFailed $e) {
        expect($e->errors)->toBe(['получател: Необходим е телефон на клиента.'])
            ->and($e->courier)->toBe('econt')
            ->and($e->courierCode)->toBe('ExInvalidParam')
            ->and($e->status)->toBe(517);
    }

    Http::assertSentCount(1);
});

it('detects wrong credentials', function () {
    Http::fake([ECONT.'*' => jsonResponse('econt/error-auth.json', 517)]);

    BgCouriers::driver('econt')->cities('Русе');
})->throws(AuthenticationFailed::class);

it('retries 5xx answers and then gives up', function () {
    Http::fake([ECONT.'*' => Http::response('Bad gateway', 502)]);

    expect(fn () => BgCouriers::driver('econt')->cities('Русе'))->toThrow(CourierUnavailable::class);

    Http::assertSentCount(3);
});

it('does not leak phone numbers into exception messages', function () {
    Http::fake([ECONT.'*' => Http::response(['type' => 'ExInvalidParam', 'message' => 'Невалиден телефон 0888 123 456 за test@example.com', 'innerErrors' => []], 517)]);

    try {
        BgCouriers::driver('econt')->createShipment(officeToOfficeRequest(overrides: ['payer' => Payer::Receiver]));
    } catch (ValidationFailed $e) {
        expect($e->getMessage())->not->toContain('0888 123 456')
            ->and($e->getMessage())->toContain('***456')
            ->and($e->getMessage())->toContain('[email]')
            ->and(implode(' ', $e->errors))->not->toContain('test@example.com');

        return;
    }

    $this->fail('Expected ValidationFailed');
});
