<?php

use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * Every driver against every operation: an operation a driver does not list must fail with
 * UnsupportedOperation before any HTTP call (stray requests fail the test), and the capability
 * tables in both READMEs must say the same as the code.
 */

const DRIVERS = ['econt', 'speedy', 'boxnow', 'sameday', 'expressone', 'evropat'];

beforeEach(function () {
    config()->set('bg-couriers.couriers.expressone.username', 'exo-user');
    config()->set('bg-couriers.couriers.expressone.password', 'exo-secret');
    config()->set('bg-couriers.couriers.evropat.api_key', 'evropat-key');
});

function callFor(Capability $capability): Closure
{
    return match ($capability) {
        Capability::Cities => fn (Courier $c) => $c->cities('Русе'),
        Capability::Streets => fn (Courier $c) => $c->streets('35', 'Борисова'),
        Capability::Offices => fn (Courier $c) => $c->offices(),
        Capability::Lockers => fn (Courier $c) => $c->lockers(),
        Capability::Quote => fn (Courier $c) => $c->quote(officeToOfficeRequest()),
        Capability::CreateShipment => fn (Courier $c) => $c->createShipment(officeToOfficeRequest()),
        Capability::Label => fn (Courier $c) => $c->label('X1'),
        Capability::Tracking => fn (Courier $c) => $c->track('X1'),
        Capability::Cancel => fn (Courier $c) => $c->cancel('X1'),
        Capability::Pickup => fn (Courier $c) => $c->requestPickup(new PickupRequest(new DateTimeImmutable('2027-01-05'))),
    };
}

/** @return iterable<string, array{string, Capability}> */
function unsupported(): iterable
{
    $cases = [];

    foreach (DRIVERS as $driver) {
        // Read from a fresh manager is not possible here (no app yet), so the expected lists are spelled out.
        $missing = [
            'econt' => [],
            'speedy' => [],
            'boxnow' => [Capability::Cities, Capability::Streets, Capability::Offices, Capability::Quote, Capability::Pickup],
            'sameday' => [Capability::Streets, Capability::Pickup],
            'expressone' => [],
            'evropat' => [Capability::Lockers],
        ][$driver];

        foreach ($missing as $capability) {
            $cases["{$driver} {$capability->value}"] = [$driver, $capability];
        }
    }

    return $cases;
}

it('lists the same capabilities as this test', function (string $driver) {
    $missing = array_map(fn (array $case) => $case[1], array_filter(iterator_to_array(unsupported()), fn (array $case) => $case[0] === $driver));
    $expected = array_values(array_filter(Capability::cases(), fn (Capability $c) => ! in_array($c, $missing, true)));
    $courier = BgCouriers::driver($driver);

    expect($courier->capabilities())->toEqualCanonicalizing($expected);

    foreach (Capability::cases() as $capability) {
        expect($courier->supports($capability))->toBe(in_array($capability, $expected, true));
    }
})->with(DRIVERS);

it('refuses an operation it does not support, without calling the courier', function (string $driver, Capability $capability) {
    $courier = BgCouriers::driver($driver);

    try {
        callFor($capability)($courier);
        test()->fail('Expected UnsupportedOperation');
    } catch (UnsupportedOperation $e) {
        expect($e->courier)->toBe($driver)
            ->and($e->getMessage())->toContain($driver);
    }
})->with(unsupported());

it('matches the capability tables in both READMEs', function (string $readme, array $rows, array $yes) {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/'.$readme);
    $lines = array_values(array_filter(explode("\n", $text), fn (string $l) => str_starts_with($l, '| ')));
    $header = array_map('trim', explode('|', trim($lines[0], '| ')));
    $columns = array_slice($header, 1);

    expect($columns)->toHaveCount(count(DRIVERS));

    foreach ($rows as $label => $capability) {
        $line = collect($lines)->first(fn (string $l) => str_starts_with($l, "| {$label} |"));
        expect($line)->not->toBeNull("Row {$label} is missing in {$readme}");
        $cells = array_slice(array_map('trim', explode('|', trim((string) $line, '| '))), 1);

        foreach (DRIVERS as $i => $driver) {
            expect(in_array($cells[$i], $yes, true))
                ->toBe(BgCouriers::driver($driver)->supports($capability), "{$readme}: {$label} for {$driver}");
        }
    }
})->with([
    'English' => ['README.md', [
        'Cities' => Capability::Cities, 'Streets' => Capability::Streets, 'Offices' => Capability::Offices,
        'Lockers' => Capability::Lockers, 'Quote' => Capability::Quote, 'Create shipment' => Capability::CreateShipment,
        'Label PDF' => Capability::Label, 'Tracking' => Capability::Tracking, 'Cancel' => Capability::Cancel,
        'Pickup request' => Capability::Pickup,
    ], ['yes']],
    'Bulgarian' => ['README.bg.md', [
        'Населени места' => Capability::Cities, 'Улици' => Capability::Streets, 'Офиси' => Capability::Offices,
        'Автомати' => Capability::Lockers, 'Цена' => Capability::Quote, 'Създаване на пратка' => Capability::CreateShipment,
        'Етикет PDF' => Capability::Label, 'Проследяване' => Capability::Tracking, 'Анулиране' => Capability::Cancel,
        'Заявка за куриер' => Capability::Pickup,
    ], ['да']],
]);

it('says how the fake behaves when a capability is dropped', function () {
    $fake = BgCouriers::fake()->withCapabilities([Capability::Tracking]);

    expect(fn () => $fake->quote(officeToOfficeRequest()))->toThrow(UnsupportedOperation::class)
        ->and($fake->track('FAKE00000001'))->toBeArray();
});
