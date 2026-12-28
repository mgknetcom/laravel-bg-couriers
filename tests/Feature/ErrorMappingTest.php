<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierException;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * The same transport failures must become the same exceptions for every courier, whatever the API.
 */

dataset('couriers', ['econt', 'speedy', 'boxnow', 'sameday', 'expressone', 'evropat']);

beforeEach(function () {
    config()->set('bg-couriers.couriers.expressone.username', 'exo-user');
    config()->set('bg-couriers.couriers.expressone.password', 'exo-secret');
    config()->set('bg-couriers.couriers.evropat.api_key', 'evropat-key');
});

/**
 * Logins work; every other call gets the given answer.
 */
function answerEverythingWith(string $body, int $status, array $headers = []): void
{
    $logins = [
        'auth-sessions' => 'boxnow/auth.json',
        'authenticate' => 'sameday/auth.json',
        'authorize' => 'expressone/authorize.json',
        'accesstoken' => 'expressone/accesstoken.json',
    ];

    Http::fake(function (Request $request) use ($logins, $body, $status, $headers) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        foreach ($logins as $suffix => $fixture) {
            if (str_ends_with($path, $suffix)) {
                return Http::response(fixtureJson($fixture));
            }
        }

        return Http::response($body, $status, $headers);
    });
}

function caught(Closure $call): CourierException
{
    try {
        $call();
    } catch (CourierException $e) {
        return $e;
    }

    test()->fail('Expected a CourierException');
}

it('reports a server error as unavailable and safe to repeat for reads', function (string $courier) {
    answerEverythingWith('{"error":"boom"}', 500, ['Content-Type' => 'application/json']);

    $e = caught(fn () => BgCouriers::driver($courier)->track('X123'));

    expect($e)->toBeInstanceOf(CourierUnavailable::class)
        ->and($e->status)->toBe(500)
        ->and($e->outcomeUnknown)->toBeFalse()
        ->and($e->courier)->toBe($courier);
})->with('couriers');

it('reports an HTML gateway page as unavailable', function (string $courier) {
    answerEverythingWith('<html><body>502 Bad Gateway</body></html>', 502, ['Content-Type' => 'text/html']);

    expect(caught(fn () => BgCouriers::driver($courier)->track('X123')))->toBeInstanceOf(CourierUnavailable::class);
})->with('couriers');

it('reports refused credentials as an authentication error', function (string $courier) {
    answerEverythingWith('{"message":"Unauthorized"}', 401, ['Content-Type' => 'application/json']);

    expect(caught(fn () => BgCouriers::driver($courier)->track('X123')))->toBeInstanceOf(AuthenticationFailed::class);
})->with('couriers');

it('reports an answer that is not JSON instead of reading it as empty', function (string $courier) {
    answerEverythingWith('<html>maintenance</html>', 200, ['Content-Type' => 'text/html']);

    $e = caught(fn () => BgCouriers::driver($courier)->track('X123'));

    expect($e)->toBeInstanceOf(CourierUnavailable::class)
        ->and($e->getMessage())->toContain('not JSON');
})->with('couriers');

it('never reports a shipment as created from an empty answer', function (string $courier) {
    answerEverythingWith('', 200);

    expect(caught(fn () => BgCouriers::driver($courier)->createShipment(match ($courier) {
        'boxnow' => lockerRequest(),
        default => officeToOfficeRequest('101', '102'),
    })))->toBeInstanceOf(CourierException::class);
})->with('couriers');

it('marks an unclear write as unknown outcome', function (string $courier) {
    answerEverythingWith('<html>maintenance</html>', 200, ['Content-Type' => 'text/html']);

    $e = caught(fn () => BgCouriers::driver($courier)->cancel('X123'));

    expect($e)->toBeInstanceOf(CourierUnavailable::class)->and($e->outcomeUnknown)->toBeTrue();
})->with('couriers');
