<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\BgCouriersManager;
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Drivers\Econt\EcontDriver;
use Mgknetcom\BgCouriers\Drivers\Fake\FakeCourier;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * The Laravel side: service provider, facade, config, publishing, command and manager errors.
 */

it('binds one manager and resolves the facade to it', function () {
    expect(app(BgCouriersManager::class))->toBe(app(BgCouriersManager::class))
        ->and(BgCouriers::getFacadeRoot())->toBe(app(BgCouriersManager::class))
        ->and(BgCouriers::driver('econt'))->toBe(BgCouriers::driver('econt'));
});

it('resolves the default courier from the contract', function () {
    config()->set('bg-couriers.default', 'econt');

    expect(app(Courier::class))->toBeInstanceOf(EcontDriver::class);
});

it('fails clearly for an unknown default courier', function () {
    config()->set('bg-couriers.default', 'nope');

    app(Courier::class);
})->throws(InvalidArgumentException::class, 'nope');

it('says which setting is missing before calling the courier', function (string $courier, string $key) {
    config()->set("bg-couriers.couriers.{$courier}.{$key}", null);
    config()->set('bg-couriers.couriers.boxnow.origin_location_id', '2');
    Http::fake();

    try {
        BgCouriers::driver($courier)->track('X1');
        test()->fail('Expected MissingConfiguration');
    } catch (MissingConfiguration $e) {
        expect($e->getMessage())->toContain($key)->and($e->courier)->toBe($courier);
    }

    Http::assertNothingSent();
})->with([
    ['econt', 'username'],
    ['econt', 'password'],
    ['speedy', 'username'],
    ['speedy', 'password'],
    ['boxnow', 'client_id'],
    ['boxnow', 'client_secret'],
    ['sameday', 'username'],
    ['sameday', 'password'],
    ['expressone', 'username'],
    ['evropat', 'api_key'],
]);

it('treats an empty string setting as missing', function () {
    config()->set('bg-couriers.couriers.evropat.api_key', '');
    Http::fake();

    BgCouriers::driver('evropat')->track('X1');
})->throws(MissingConfiguration::class);

it('lets an app replace a built-in courier or add its own', function () {
    BgCouriers::extend('cvc', fn () => (new FakeCourier)->as('cvc'));
    BgCouriers::extend('econt', fn () => (new FakeCourier)->as('econt'));

    expect(BgCouriers::driver('cvc'))->toBeInstanceOf(FakeCourier::class)
        ->and(BgCouriers::driver('cvc')->name())->toBe('cvc')
        ->and(BgCouriers::driver('econt'))->toBeInstanceOf(FakeCourier::class);
});

it('reads the sandbox switch per courier', function () {
    config()->set('bg-couriers.couriers.econt.sandbox', false);
    Http::fake(['ee.econt.com/*' => Http::response(['cities' => []])]);

    BgCouriers::driver('econt')->cities('Русе');

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://ee.econt.com/services/'));
});

it('publishes the config file', function () {
    $target = config_path('bg-couriers.php');
    File::delete($target);

    Artisan::call('vendor:publish', ['--tag' => 'bg-couriers-config']);

    expect(File::exists($target))->toBeTrue()
        ->and(File::get($target))->toBe(File::get(dirname(__DIR__, 2).'/config/bg-couriers.php'));

    File::delete($target);
});

it('keeps secrets out of the config file and reads them from the environment', function () {
    $config = File::get(dirname(__DIR__, 2).'/config/bg-couriers.php');

    expect($config)->not->toMatch('/[\'"](password|api_key|client_secret)[\'"]\s*=>\s*[\'"][^\'"]+[\'"]/')
        ->and($config)->toContain("env('ECONT_PASSWORD')");
});

it('registers the sync command', function () {
    expect(array_keys(Artisan::all()))->toContain('bg-couriers:sync');
});
