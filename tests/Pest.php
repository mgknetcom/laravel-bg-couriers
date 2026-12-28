<?php

use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Feature');
uses(TestCase::class)->group('live')->in('Live');
uses()->group('arch')->in('Arch');

/**
 * Raw fixture text, e.g. fixtureText('econt/cities.json').
 */
function fixtureText(string $path): string
{
    $file = __DIR__.'/Fixtures/'.$path;

    if (! is_file($file)) {
        throw new RuntimeException("Missing fixture {$path}");
    }

    return (string) file_get_contents($file);
}

/**
 * @return array<string, mixed>
 */
function fixtureJson(string $path): array
{
    return json_decode(fixtureText($path), true, flags: JSON_THROW_ON_ERROR);
}

function jsonResponse(string $path, int $status = 200): mixed
{
    return Http::response(fixtureJson($path), $status);
}

function officeToOfficeRequest(string $from = '9035', string $to = '1127', array $overrides = []): ShipmentRequest
{
    return new ShipmentRequest(...array_merge([
        'sender' => Party::atOffice('Test Sender', '0880000001', $from),
        'receiver' => Party::atOffice('Test Receiver', '0880000002', $to, 'receiver@example.test'),
        'parcels' => [new Parcel(1.5)],
        'contents' => 'Books',
        'codAmountCents' => 2550,
        'declaredValueCents' => 2550,
        'payer' => Payer::Sender,
        'reference' => 'ORDER-1',
    ], $overrides));
}

function addressRequest(array $overrides = []): ShipmentRequest
{
    return new ShipmentRequest(...array_merge([
        'sender' => Party::atOffice('Test Sender', '0880000001', '9035'),
        'receiver' => Party::atAddress('Test Receiver', '0880000002', new Address(
            cityName: 'Русе',
            postCode: '7000',
            street: 'ул. Александровска',
            streetNo: '1',
            floor: '2',
            cityId: '35',
        )),
        'parcels' => [new Parcel(2.0, 30, 20, 10)],
        'contents' => 'Clothes',
        'payer' => Payer::Receiver,
    ], $overrides));
}

function lockerRequest(string $locker = '4021'): ShipmentRequest
{
    return officeToOfficeRequest(overrides: [
        'receiver' => Party::atLocker('Test Receiver', '0880000002', $locker, 'receiver@example.test'),
    ]);
}
