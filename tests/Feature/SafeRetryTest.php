<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

it('retries reads after a server error', function () {
    Http::fakeSequence('demo.econt.com/*')
        ->push('', 503)
        ->push(fixtureText('econt/cities.json'), 200, ['Content-Type' => 'application/json']);

    expect(BgCouriers::driver('econt')->cities('Русе'))->not->toBeEmpty();

    Http::assertSentCount(2);
});

it('never retries a shipment create that got a server error', function (string $courier, string $host) {
    Http::fake([$host => Http::response('', 504)]);

    try {
        BgCouriers::driver($courier)->createShipment(officeToOfficeRequest());
        test()->fail('Expected CourierUnavailable');
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeTrue()->and($e->status)->toBe(504);
    }

    Http::assertSentCount(1);
})->with([
    'econt' => ['econt', 'demo.econt.com/*'],
    'speedy' => ['speedy', 'api.speedy.bg/*'],
]);

it('never retries a shipment create that timed out', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    try {
        BgCouriers::driver('econt')->createShipment(officeToOfficeRequest());
        test()->fail('Expected CourierUnavailable');
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeTrue()
            ->and($e->getMessage())->toContain('may have been done');
    }

    Http::assertSentCount(0);
});

it('marks read failures as safe to repeat', function () {
    Http::fake(fn () => throw new ConnectionException('timed out'));

    try {
        BgCouriers::driver('econt')->cities('Русе');
        test()->fail('Expected CourierUnavailable');
    } catch (CourierUnavailable $e) {
        expect($e->outcomeUnknown)->toBeFalse();
    }
});

it('lets the app run raw writes without retries', function () {
    Http::fake(['api.speedy.bg/*' => Http::response('', 502)]);

    $speedy = BgCouriers::driver('speedy');

    expect(fn () => $speedy->withoutRetries(fn ($driver) => $driver->call('pickup', [])))
        ->toThrow(CourierUnavailable::class);

    Http::assertSentCount(1);
});
