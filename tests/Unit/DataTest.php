<?php

use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PriceLine;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;

it('needs an address or an office for a party', function () {
    new Party('Иван', '0888123456');
})->throws(InvalidArgumentException::class);

it('builds parties for each delivery type', function () {
    expect(Party::atOffice('A', '1', '1127')->toOffice())->toBeTrue()
        ->and(Party::atLocker('A', '1', 'L1')->officeType)->toBe(OfficeType::Locker)
        ->and(Party::atAddress('A', '1', new Address('Русе'))->toOffice())->toBeFalse();
});

it('rejects empty or negative shipment data', function (array $overrides) {
    officeToOfficeRequest(overrides: $overrides);
})->with([
    'no parcels' => [['parcels' => []]],
    'negative cod' => [['codAmountCents' => -1]],
    'negative declared value' => [['declaredValueCents' => -5]],
])->throws(InvalidArgumentException::class);

it('rejects a parcel without weight', function () {
    new Parcel(0);
})->throws(InvalidArgumentException::class);

it('sums the weight and knows about cod', function () {
    $request = officeToOfficeRequest(overrides: ['parcels' => [new Parcel(1.2), new Parcel(0.35)], 'codAmountCents' => 0]);

    expect($request)->toBeInstanceOf(ShipmentRequest::class)
        ->and($request->totalWeightKg())->toBe(1.55)
        ->and($request->hasCod())->toBeFalse()
        ->and($request->hasDeclaredValue())->toBeTrue();
});

it('joins an address line', function () {
    expect((new Address('Русе', street: 'ул. Борисова', streetNo: '10', entrance: 'А', quarter: 'Център'))->line())
        ->toBe('Център ул. Борисова 10 вх. А');
});

it('joins block, entrance, floor, apartment and note into details', function () {
    $address = new Address('София', quarter: 'Младост 1', block: '12', entrance: 'Б', floor: '3', apartment: '45', note: 'звънец 45');

    expect($address->details())->toBe('бл. 12, вх. Б, ет. 3, ап. 45, звънец 45')
        ->and($address->line())->toBe('Младост 1 бл. 12, вх. Б, ет. 3, ап. 45, звънец 45')
        ->and((new Address('София'))->details())->toBeNull();
});

it('knows final statuses', function () {
    expect(TrackingStatus::Delivered->isFinal())->toBeTrue()
        ->and(TrackingStatus::InTransit->isFinal())->toBeFalse();
});

it('keeps the price breakdown optional', function () {
    $quote = new Quote('econt', 421);

    expect($quote->delivery)->toBeNull()
        ->and($quote->codFee)->toBeNull()
        ->and($quote->insuranceFee)->toBeNull()
        ->and($quote->vatCents)->toBeNull()
        ->and($quote->hasBreakdown())->toBeFalse()
        ->and((new Quote('speedy', 552, vatCents: 92))->hasBreakdown())->toBeTrue();
});

it('adds the VAT to a price line only when the rate is known', function () {
    expect((new PriceLine(400, 20.0))->withVatCents())->toBe(480)
        ->and((new PriceLine(55, 20.0))->withVatCents())->toBe(66)
        ->and((new PriceLine(50, 0.0))->withVatCents())->toBe(50)
        ->and((new PriceLine(378))->withVatCents())->toBeNull();
});
