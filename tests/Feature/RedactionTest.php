<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Exceptions\CourierException;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Facades\BgCouriers;
use Mgknetcom\BgCouriers\Support\Redactor;

/*
 * No secret and no personal value may reach an exception: its message, its field errors or any other
 * public property. Exceptions end up in logs and error trackers.
 */

const LEAKS = ['0888123456', '888123456', '+359888123456', 'ivan.petrov@example.bg', 'top-secret-password', 'secret-user', 'secret-api-key'];

dataset('couriers', ['econt', 'speedy', 'boxnow', 'sameday', 'expressone', 'evropat']);

beforeEach(function () {
    foreach (['econt', 'speedy', 'sameday', 'expressone'] as $courier) {
        config()->set("bg-couriers.couriers.{$courier}.username", 'secret-user');
        config()->set("bg-couriers.couriers.{$courier}.password", 'top-secret-password');
    }
    config()->set('bg-couriers.couriers.boxnow.client_secret', 'top-secret-password');
    config()->set('bg-couriers.couriers.evropat.api_key', 'secret-api-key');
});

/** Everything an exception exposes, as one string. */
function exposed(CourierException $e): string
{
    return $e->getMessage().' '.json_encode(get_object_vars($e), JSON_UNESCAPED_UNICODE);
}

/** An answer that repeats the receiver's data in every field a courier might use for errors. */
function echoingAnswer(int $status): array
{
    $text = 'Invalid receiver phone 0888123456 (+359 888 123 456) or email ivan.petrov@example.bg';

    return [
        'message' => $text,
        'errorMessage' => $text,
        'error' => ['message' => $text, 'context' => $text],
        'errors' => ['phone' => [$text], 'email' => [$text]],
        'type' => 'ExInvalidParam',
        'status' => 0,
        'innerErrors' => [['message' => $text, 'fields' => ['receiver.phone']]],
    ];
}

function failWith(int $status, array $json): void
{
    Http::fake(function (Request $request) use ($status, $json) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, 'auth-sessions') => Http::response(fixtureJson('boxnow/auth.json')),
            str_ends_with($path, 'authenticate') => Http::response(fixtureJson('sameday/auth.json')),
            str_ends_with($path, 'authorize') => Http::response(fixtureJson('expressone/authorize.json')),
            str_ends_with($path, 'accesstoken') => Http::response(fixtureJson('expressone/accesstoken.json')),
            default => Http::response($json, $status),
        };
    });
}

function leakyRequest(string $courier): ShipmentRequest
{
    return officeToOfficeRequest('101', '102', [
        'sender' => Party::atOffice('Иван Петров', '0888123456', '101', 'ivan.petrov@example.bg'),
        'receiver' => $courier === 'boxnow'
            ? Party::atLocker('Иван Петров', '0888123456', '4021', 'ivan.petrov@example.bg')
            : Party::atOffice('Иван Петров', '0888123456', '102', 'ivan.petrov@example.bg'),
    ]);
}

it('keeps phones and emails out of validation errors', function (string $courier, int $status) {
    failWith($status, echoingAnswer($status));

    try {
        BgCouriers::driver($courier)->createShipment(leakyRequest($courier));
        test()->fail('Expected an exception');
    } catch (CourierException $e) {
        foreach (LEAKS as $leak) {
            expect(exposed($e))->not->toContain($leak);
        }
    }
})->with('couriers')->with([400, 422, 517, 200]);

it('keeps credentials out of login errors', function (string $courier) {
    Http::fake(fn () => Http::response(['message' => 'Wrong login secret-user / top-secret-password / secret-api-key'], 401));

    try {
        BgCouriers::driver($courier)->track('X1');
        test()->fail('Expected an exception');
    } catch (CourierException $e) {
        foreach (LEAKS as $leak) {
            expect(exposed($e))->not->toContain($leak);
        }
    }
})->with('couriers');

it('never chains the HTTP exception, whose message holds the URL and the body', function (string $courier) {
    failWith(500, ['message' => 'down']);

    try {
        BgCouriers::driver($courier)->track('X1');
    } catch (CourierException $e) {
        expect($e->getPrevious())->toBeNull();
    }
})->with('couriers');

it('redacts every secret key at any depth', function () {
    $data = Redactor::array([
        'password' => 'p', 'clientKey' => 'k', 'api_key' => 'k', 'X-Access-Token' => 't', 'authorization_code' => 'c',
        'nested' => ['deeper' => ['token' => 't', 'phone' => '0888123456', 'email' => 'a@b.bg', 'ok' => 'Русе']],
        'note' => 'call 0888 123 456 or a@b.bg',
    ]);

    expect($data['password'])->toBe('[secret]')
        ->and($data['clientKey'])->toBe('[secret]')
        ->and($data['api_key'])->toBe('[secret]')
        ->and($data['X-Access-Token'])->toBe('[secret]')
        ->and($data['authorization_code'])->toBe('[secret]')
        ->and($data['nested']['deeper']['token'])->toBe('[secret]')
        ->and($data['nested']['deeper']['phone'])->toBe('[redacted]')
        ->and($data['nested']['deeper']['email'])->toBe('[redacted]')
        ->and($data['nested']['deeper']['ok'])->toBe('Русе')
        ->and($data['note'])->toBe('call ***456 or [email]');
});

it('redacts field errors too', function () {
    $e = new ValidationFailed('econt', 'Bad phone 0888123456', ['phone' => 'Bad phone 0888123456', 'email' => 'Bad ivan@example.bg']);

    expect($e->getMessage())->toBe('[econt] Bad phone ***456')
        ->and($e->errors)->toBe(['phone' => 'Bad phone ***456', 'email' => 'Bad [email]']);
});
