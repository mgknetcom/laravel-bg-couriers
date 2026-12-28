<?php

use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Limits;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Destination;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

function edgeOffice(string $id = '1'): Party
{
    return Party::atOffice('Иван Петров', '0888123456', $id);
}

describe('parcels', function () {
    it('rejects a weight that is not a positive number', function (float $kg) {
        new Parcel($kg);
    })->with([0.0, -1.0, NAN, INF])->throws(InvalidArgumentException::class, 'weight');

    it('rejects sides that are zero or negative', function (array $sides) {
        new Parcel(1.0, ...$sides);
    })->with([
        'width' => [[0, 10, 10]],
        'height' => [[10, -1, 10]],
        'length' => [[10, 10, 0]],
    ])->throws(InvalidArgumentException::class, 'greater than zero');

    it('accepts very light parcels and parcels without size', function () {
        expect((new Parcel(0.001))->weightKg)->toBe(0.001)
            ->and((new Parcel(1.0))->widthCm)->toBeNull();
    });
});

describe('shipment requests', function () {
    it('only takes a list of parcels', function (array $parcels) {
        new ShipmentRequest(edgeOffice(), edgeOffice('2'), $parcels);
    })->with([
        'not a parcel' => [[new Parcel(1.0), ['weight' => 2]]],
        'keyed' => [['a' => new Parcel(1.0)]],
    ])->throws(InvalidArgumentException::class, 'list of Parcel');

    it('sums weights without float noise', function () {
        $request = new ShipmentRequest(edgeOffice(), edgeOffice('2'), [new Parcel(0.1), new Parcel(0.2), new Parcel(0.7)]);

        expect($request->totalWeightKg())->toBe(1.0);
    });

    it('treats zero cash on delivery and zero value as none', function () {
        $request = new ShipmentRequest(edgeOffice(), edgeOffice('2'), [new Parcel(1.0)], codAmountCents: 0, declaredValueCents: 0);

        expect($request->hasCod())->toBeFalse()->and($request->hasDeclaredValue())->toBeFalse();
    });

    it('keeps very long texts and Bulgarian characters as they are', function () {
        $long = str_repeat('Дълго описание с кирилица ', 40);
        $request = new ShipmentRequest(edgeOffice(), edgeOffice('2'), [new Parcel(1.0)], contents: $long, reference: 'Поръчка №1');

        expect($request->contents)->toBe($long)
            ->and(mb_strlen($request->contents))->toBe(1040)
            ->and($request->reference)->toBe('Поръчка №1');
    });
});

describe('parties and addresses', function () {
    it('needs a name and a phone', function (string $name, string $phone) {
        Party::atOffice($name, $phone, '1');
    })->with([['', '0888123456'], ['   ', '0888123456'], ['Иван', ''], ['Иван', ' ']])
        ->throws(InvalidArgumentException::class, 'name and a phone');

    it('needs a city name', function () {
        new Address('  ');
    })->throws(InvalidArgumentException::class, 'city');

    it('treats an empty office id as no office', function () {
        new Party('Иван', '0888123456', officeId: '');
    })->throws(InvalidArgumentException::class);

    it('builds the address line in Bulgarian and skips empty parts', function () {
        $address = new Address('София', street: 'ул. Шипка', streetNo: '6', block: '', entrance: 'Б', floor: null, apartment: '7', quarter: 'Оборище');

        expect($address->line())->toBe('Оборище ул. Шипка 6 вх. Б, ап. 7')
            ->and((new Address('София'))->line())->toBe('')
            ->and((new Address('София'))->details())->toBeNull();
    });
});

describe('pickup requests', function () {
    it('needs times like 09:30', function (string $from, string $until) {
        new PickupRequest(new DateTimeImmutable('2027-01-05'), $from, $until);
    })->with([['9:00', '17:00'], ['09:00', '24:00'], ['09:60', '17:00'], ['noon', '17:00']])
        ->throws(InvalidArgumentException::class, '09:30');

    it('needs a window that ends after it starts', function () {
        new PickupRequest(new DateTimeImmutable('2027-01-05'), '12:00', '12:00');
    })->throws(InvalidArgumentException::class, 'end after');

    it('rejects zero parcels or a weight that is not positive', function (?int $parcels, ?float $kg) {
        new PickupRequest(new DateTimeImmutable('2027-01-05'), parcels: $parcels, weightKg: $kg);
    })->with([[0, null], [null, 0.0], [null, -2.0]])->throws(InvalidArgumentException::class);

    it('formats the window with the date', function () {
        $pickup = new PickupRequest(new DateTimeImmutable('2027-01-05 23:59'), '08:15', '18:45');

        expect($pickup->from())->toBe('2027-01-05 08:15:00')->and($pickup->until())->toBe('2027-01-05 18:45:00');
    });
});

describe('limits and labels', function () {
    it('checks weight and size in any orientation', function () {
        $limits = new Limits([Destination::Locker], maxWeightKg: 20.0, maxSizeCm: [36, 45, 60]);

        expect($limits->fits(new Parcel(20.0, 60, 36, 45)))->toBeTrue()
            ->and($limits->fits(new Parcel(20.01)))->toBeFalse()
            ->and($limits->fits(new Parcel(1.0, 61, 10, 10)))->toBeFalse()
            ->and($limits->fits(new Parcel(1.0, 40, 40, 40)))->toBeFalse()
            ->and($limits->fits(new Parcel(1.0, 100)))->toBeTrue()
            ->and($limits->delivers(Destination::Locker))->toBeTrue()
            ->and($limits->delivers(Destination::Address))->toBeFalse();
    });

    it('knows what a label covers and whether it is a PDF', function () {
        expect((new Label('x', 'A1', '%PDF-1.7'))->covers())->toBe(['A1'])
            ->and((new Label('x', 'A1', '%PDF', trackingNumbers: ['A1', 'A2']))->covers())->toBe(['A1', 'A2'])
            ->and((new Label('x', 'A1', '<html>'))->isPdf())->toBeFalse();
    });
});

describe('money and phones', function () {
    it('converts amounts to cents with half up rounding', function (mixed $amount, int $cents) {
        expect(Money::toCents($amount))->toBe($cents);
    })->with([
        [19.99, 1999], [0.1 + 0.2, 30], ['12.345', 1235], ['12.344', 1234], [0.005, 1],
        ['7', 700], [7, 700], [null, 0], ['', 0], [-3.5, -350], [1234567.89, 123456789],
    ]);

    it('converts cents back and formats them', function () {
        expect(Money::fromCents(1999))->toBe(19.99)
            ->and(Money::fromCents(5))->toBe(0.05)
            ->and(Money::format(5))->toBe('0.05')
            ->and(Money::format(123456))->toBe('1234.56');
    });

    it('turns Bulgarian numbers into international ones', function (string $in, string $out) {
        expect(Phone::international($in))->toBe($out);
    })->with([
        ['0888 123 456', '+359888123456'],
        ['(0888) 123-456', '+359888123456'],
        ['00359888123456', '+359888123456'],
        ['+359 888 123 456', '+359888123456'],
        ['359888123456', '+359888123456'],
        ['+30 210 1234567', '+302101234567'],
    ]);
});

it('ends tracking only when delivered, returned or cancelled', function () {
    $final = array_values(array_filter(TrackingStatus::cases(), fn (TrackingStatus $s) => $s->isFinal()));

    // A refused shipment is still on its way back to the sender.
    expect($final)->toBe([TrackingStatus::Delivered, TrackingStatus::Returned, TrackingStatus::Cancelled]);
});
