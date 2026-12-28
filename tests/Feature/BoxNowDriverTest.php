<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

const BOXNOW = 'https://api-stage.boxnow.bg/api/v1/';

function boxnowLockerRequest(array $overrides = []): ShipmentRequest
{
    return officeToOfficeRequest(overrides: array_merge([
        'sender' => Party::atAddress('Shop Ltd', '0880000001', new Address('Русе', '7000')),
        'receiver' => Party::atLocker('Test Receiver', '0880 000 002', '4021', 'receiver@example.test'),
    ], $overrides));
}

it('supports lockers but not quotes, cities or offices', function () {
    $boxnow = BgCouriers::driver('boxnow');

    expect($boxnow->supports(Capability::Lockers))->toBeTrue()
        ->and($boxnow->supports(Capability::Quote))->toBeFalse()
        ->and($boxnow->supports(Capability::Cities))->toBeFalse()
        ->and($boxnow->supports(Capability::Offices))->toBeFalse()
        ->and(fn () => $boxnow->quote(boxnowLockerRequest()))->toThrow(UnsupportedOperation::class, 'quote')
        ->and(fn () => $boxnow->cities('София'))->toThrow(UnsupportedOperation::class)
        ->and(fn () => $boxnow->offices())->toThrow(UnsupportedOperation::class);
});

it('gets a token once and lists lockers', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'destinations*' => jsonResponse('boxnow/destinations.json'),
    ]);
    $boxnow = BgCouriers::driver('boxnow');

    $all = $boxnow->lockers();
    $ruse = $boxnow->lockers('7000');
    $sofia = $boxnow->lockers('софия');

    expect($all)->toHaveCount(2)
        ->and($all[0]->id)->toBe('4021')
        ->and($all[0]->isLocker())->toBeTrue()
        ->and($all[0]->name)->toBe('Витоша 1')
        ->and($all[0]->address)->toBe('бул. Витоша 1')
        ->and($all[0]->latitude)->toBe(42.6977)
        ->and($ruse)->toHaveCount(1)
        ->and($ruse[0]->id)->toBe('5133')
        ->and($sofia[0]->id)->toBe('4021');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $r) => $r->url() === BOXNOW.'auth-sessions'
        && $r['grant_type'] === 'client_credentials'
        && $r['client_id'] === 'boxnow-client'
        && $r['client_secret'] === 'boxnow-secret');
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), BOXNOW.'destinations?locationType=apm')
        && $r->hasHeader('Authorization', 'Bearer fixture-token-1'));
});

it('creates a delivery request with cash on delivery', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'delivery-requests' => jsonResponse('boxnow/delivery-request.json'),
    ]);

    $shipment = BgCouriers::driver('boxnow')->createShipment(boxnowLockerRequest([
        'parcels' => [new Parcel(1.5), new Parcel(0.5)],
        'declaredValueCents' => 4000,
    ]));

    expect($shipment->trackingNumber)->toBe('1234567890')
        ->and($shipment->raw['referenceNumber'])->toBe('9100001234');

    Http::assertSent(fn (Request $r) => $r->url() === BOXNOW.'delivery-requests'
        && $r['orderNumber'] === 'ORDER-1'
        && $r['invoiceValue'] === '40.00'
        && $r['paymentMode'] === 'cod'
        && $r['amountToBeCollected'] === '25.50'
        && $r['allowReturn'] === true
        && $r['origin'] === ['contactName' => 'Shop Ltd', 'contactNumber' => '+359880000001', 'locationId' => '2']
        && $r['destination'] === [
            'contactName' => 'Test Receiver',
            'contactNumber' => '+359880000002',
            'contactEmail' => 'receiver@example.test',
            'locationId' => '4021',
        ]
        && $r['items'] === [
            ['id' => 'ORDER-1-1', 'name' => 'Books', 'value' => '20.00', 'weight' => 1.5],
            ['id' => 'ORDER-1-2', 'name' => 'Books', 'value' => '20.00', 'weight' => 0.5],
        ]);
});

it('creates a prepaid request with a generated order number', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'delivery-requests' => jsonResponse('boxnow/delivery-request.json'),
    ]);

    BgCouriers::driver('boxnow')->createShipment(boxnowLockerRequest(['codAmountCents' => null, 'declaredValueCents' => null, 'reference' => null]));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'delivery-requests')
        && $r['paymentMode'] === 'prepaid'
        && $r['amountToBeCollected'] === '0.00'
        && str_starts_with($r['orderNumber'], 'bgc-'));
});

it('refuses door delivery', function () {
    BgCouriers::driver('boxnow')->createShipment(addressRequest());
})->throws(ValidationFailed::class, 'lockers only');

it('downloads the label', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'parcels/1234567890/label.pdf' => Http::response(fixtureText('boxnow/label.pdf'), 200, ['Content-Type' => 'application/pdf']),
    ]);

    expect(BgCouriers::driver('boxnow')->label('1234567890')->isPdf())->toBeTrue();
});

it('tracks a parcel oldest first', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'parcels*' => jsonResponse('boxnow/parcels.json'),
    ]);

    $events = BgCouriers::driver('boxnow')->track('1234567890');

    expect(array_map(fn ($e) => $e->status, $events))->toBe([
        TrackingStatus::Created,
        TrackingStatus::InTransit,
        TrackingStatus::ReadyForPickup,
        TrackingStatus::Delivered,
    ])
        ->and($events[3]->location)->toBe('BOX NOW Витоша');

    Http::assertSent(fn (Request $r) => $r->url() === BOXNOW.'parcels?parcelId=1234567890');
});

it('reports an unknown parcel', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'parcels*' => jsonResponse('boxnow/parcels-empty.json'),
    ]);

    BgCouriers::driver('boxnow')->track('0000000000');
})->throws(ValidationFailed::class, 'Unknown parcel');

it('cancels a parcel', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'parcels/1234567890:cancel' => Http::response(null, 200),
    ]);

    BgCouriers::driver('boxnow')->cancel('1234567890');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === BOXNOW.'parcels/1234567890:cancel');
});

it('maps P-codes to validation errors', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'delivery-requests' => jsonResponse('boxnow/error-p402.json', 400),
    ]);

    try {
        BgCouriers::driver('boxnow')->createShipment(boxnowLockerRequest());
        $this->fail('Expected ValidationFailed');
    } catch (ValidationFailed $e) {
        expect($e->courierCode)->toBe('P402')
            ->and($e->errors)->toHaveKey('P402');
    }
});

it('refreshes an expired token once', function () {
    Http::fake([
        BOXNOW.'auth-sessions' => Http::sequence()
            ->push(['access_token' => 'old', 'expires_in' => 3600])
            ->push(['access_token' => 'new', 'expires_in' => 3600]),
        BOXNOW.'parcels*' => Http::sequence()
            ->push(fixtureJson('boxnow/error-401.json'), 401)
            ->push(fixtureJson('boxnow/parcels.json')),
    ]);

    expect(BgCouriers::driver('boxnow')->track('1234567890'))->toHaveCount(4);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'parcels') && $r->hasHeader('Authorization', 'Bearer new'));
});

it('fails clearly on wrong client credentials', function () {
    Http::fake([BOXNOW.'auth-sessions' => jsonResponse('boxnow/error-401.json', 401)]);

    BgCouriers::driver('boxnow')->lockers();
})->throws(AuthenticationFailed::class, 'client id or secret');

it('sends the partner header when configured', function () {
    config()->set('bg-couriers.couriers.boxnow.partner_id', '77');
    Http::fake([
        BOXNOW.'auth-sessions' => jsonResponse('boxnow/auth.json'),
        BOXNOW.'destinations*' => jsonResponse('boxnow/destinations.json'),
    ]);

    BgCouriers::driver('boxnow')->lockers();

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'destinations') && $r->hasHeader('X-PartnerID', '77'));
});
