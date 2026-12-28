<?php

use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

function fakeEcontLists(): void
{
    Http::fake([
        'demo.econt.com/*getCities.json' => jsonResponse('econt/cities.json'),
        'demo.econt.com/*getOffices.json' => jsonResponse('econt/offices.json'),
    ]);
}

it('loads Econt cities, offices and lockers into the cache', function () {
    fakeEcontLists();

    $this->artisan('bg-couriers:sync', ['driver' => ['econt']])
        ->expectsOutput('econt: 6 cities, 4 offices, 1 lockers')
        ->assertSuccessful();

    // One call per whole-country list, and lookups afterwards come from the cache.
    Http::assertSentCount(2);
    BgCouriers::driver('econt')->offices('35');
    BgCouriers::driver('econt')->cities('Русе');
    Http::assertSentCount(2);
});

it('reloads lists that are still cached', function () {
    fakeEcontLists();

    BgCouriers::driver('econt')->offices();
    Http::assertSentCount(1);

    BgCouriers::driver('econt')->sync();

    Http::assertSentCount(3);
});

it('skips couriers that are not configured when no driver is named', function () {
    config()->set('bg-couriers.couriers', ['econt' => config('bg-couriers.couriers.econt'), 'speedy' => ['username' => null]]);
    fakeEcontLists();

    $this->artisan('bg-couriers:sync')
        ->expectsOutput('econt: 6 cities, 4 offices, 1 lockers')
        ->expectsOutput('speedy: skipped, not configured')
        ->assertSuccessful();
});

it('fails when the courier is down', function () {
    Http::fake(['demo.econt.com/*' => Http::response('', 503)]);

    $this->artisan('bg-couriers:sync', ['driver' => ['econt']])->assertFailed();
});

it('keeps going after one courier fails and reports the failure', function () {
    Http::fake([
        'demo.econt.com/*' => Http::response('', 503),
        'api.speedy.bg/*' => jsonResponse('speedy/offices.json'),
    ]);

    $this->artisan('bg-couriers:sync', ['driver' => ['econt', 'speedy']])
        ->expectsOutputToContain('[econt]')
        ->expectsOutputToContain('speedy: ')
        ->assertFailed();
});

it('fails for a courier asked by name that is not configured', function () {
    config()->set('bg-couriers.couriers.evropat.api_key', null);
    Http::fake();

    $this->artisan('bg-couriers:sync', ['driver' => ['evropat']])
        ->expectsOutputToContain('api_key')
        ->assertFailed();

    Http::assertNothingSent();
});

it('fills the cache so lookups need no HTTP afterwards', function () {
    Http::fake(['api.speedy.bg/*' => jsonResponse('speedy/offices.json')]);

    $this->artisan('bg-couriers:sync', ['driver' => ['speedy']])->assertSuccessful();
    $sent = count(Http::recorded());

    BgCouriers::driver('speedy')->offices();
    BgCouriers::driver('speedy')->lockers();

    expect(count(Http::recorded()))->toBe($sent);
});
