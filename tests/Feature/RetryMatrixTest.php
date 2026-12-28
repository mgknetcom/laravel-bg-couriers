<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Exceptions\CourierException;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * The retry rule for every driver: reads are retried on server errors and timeouts, writes
 * (create, cancel, pickup) are sent exactly once and say that the outcome is unknown.
 */

dataset('couriers', ['econt', 'speedy', 'boxnow', 'sameday', 'expressone', 'evropat']);

const LOGINS = ['auth-sessions' => 'boxnow/auth.json', 'authenticate' => 'sameday/auth.json', 'authorize' => 'expressone/authorize.json', 'accesstoken' => 'expressone/accesstoken.json'];

beforeEach(function () {
    config()->set('bg-couriers.couriers.expressone.username', 'exo-user');
    config()->set('bg-couriers.couriers.expressone.password', 'exo-secret');
    config()->set('bg-couriers.couriers.evropat.api_key', 'evropat-key');
    config()->set('bg-couriers.couriers.evropat.sender_destination_id', '273');
    config()->set('bg-couriers.http.retries', 2);
});

function isLogin(Request $request): bool
{
    $path = (string) parse_url($request->url(), PHP_URL_PATH);

    return collect(LOGINS)->keys()->contains(fn (string $suffix) => str_ends_with($path, $suffix));
}

/** Logins work, everything else gets $answer (a response or a Closure that throws). */
function everythingElse(mixed $answer): void
{
    Http::fake(function (Request $request) use ($answer) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        foreach (LOGINS as $suffix => $fixture) {
            if (str_ends_with($path, $suffix)) {
                return Http::response(fixtureJson($fixture));
            }
        }

        return $answer instanceof Closure ? $answer() : $answer;
    });
}

function nonLoginCalls(): int
{
    return collect(Http::recorded())->reject(fn (array $pair) => isLogin($pair[0]))->count();
}

function writesOf(string $courier): array
{
    $receiver = $courier === 'boxnow'
        ? Party::atLocker('Test Receiver', '0880000002', '4021')
        : Party::atAddress('Test Receiver', '0880000002', new Address('Русе', '7000', 'ул. Борисова', '1', cityId: '35'));
    $contact = Party::atAddress('Test Sender', '0880000001', new Address('Русе', '7000', 'ул. Борисова', '2', cityId: '35'));
    // An address sender, so no driver has to look up an office (a read) before the write.
    $request = officeToOfficeRequest('101', '102', ['sender' => $courier === 'boxnow' ? Party::atOffice('Test Sender', '0880000001', '101') : $contact, 'receiver' => $receiver]);

    $writes = [
        'create' => fn ($c) => $c->createShipment($request),
        'cancel' => fn ($c) => $c->cancel('X1'),
    ];

    if (BgCouriers::driver($courier)->supports(Capability::Pickup)) {
        $writes['pickup'] = fn ($c) => $c->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05'), trackingNumbers: ['X1'], contact: $contact));
    }

    return $writes;
}

it('sends every write once after a server error', function (string $courier) {
    foreach (writesOf($courier) as $name => $write) {
        everythingElse(Http::response('{"message":"down"}', 503));
        $before = nonLoginCalls();

        try {
            $write(BgCouriers::driver($courier));
            test()->fail("{$name} did not fail");
        } catch (CourierUnavailable $e) {
            expect($e->outcomeUnknown)->toBeTrue("{$name} should report an unknown outcome");
        }

        expect(nonLoginCalls() - $before)->toBeLessThanOrEqual(1, "{$name} was sent more than once");
    }
})->with('couriers');

it('sends every write once after a timeout', function (string $courier) {
    foreach (writesOf($courier) as $name => $write) {
        everythingElse(fn () => throw new ConnectionException('Operation timed out'));

        try {
            $write(BgCouriers::driver($courier));
            test()->fail("{$name} did not fail");
        } catch (CourierUnavailable $e) {
            expect($e->outcomeUnknown)->toBeTrue("{$name} should report an unknown outcome")
                ->and($e->getMessage())->toContain('check before sending it again');
        }
    }
})->with('couriers');

it('retries reads on server errors as often as configured', function (string $courier, int $retries) {
    config()->set('bg-couriers.http.retries', $retries);
    everythingElse(Http::response('{"message":"down"}', 503));

    expect(fn () => BgCouriers::driver($courier)->track('X1'))->toThrow(CourierUnavailable::class)
        ->and(nonLoginCalls())->toBe($retries + 1);
})->with('couriers')->with([0, 2]);

it('does not retry a read the courier rejected', function (string $courier) {
    everythingElse(Http::response('{"message":"bad"}', 400));

    expect(fn () => BgCouriers::driver($courier)->track('X1'))->toThrow(CourierException::class)
        ->and(nonLoginCalls())->toBe(1);
})->with('couriers');

it('retries reads again after a failed write', function (string $courier) {
    everythingElse(Http::response('{"message":"down"}', 503));
    $driver = BgCouriers::driver($courier);

    try {
        $driver->cancel('X1');
    } catch (CourierUnavailable) {
    }

    $before = nonLoginCalls();

    expect(fn () => $driver->track('X1'))->toThrow(CourierUnavailable::class)
        ->and(nonLoginCalls() - $before)->toBe(3);
})->with('couriers');
