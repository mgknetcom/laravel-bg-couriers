<?php

use Mgknetcom\BgCouriers\Enums\TrackingStatus as S;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

/*
 * Every raw status each courier documents, mapped to the shared TrackingStatus. The mapping
 * methods are private, so they are called on a real driver instance.
 */

beforeEach(function () {
    config()->set('bg-couriers.couriers.expressone.username', 'exo-user');
    config()->set('bg-couriers.couriers.expressone.password', 'exo-secret');
    config()->set('bg-couriers.couriers.evropat.api_key', 'evropat-key');
});

function mapped(string $courier, mixed $raw): S
{
    $driver = BgCouriers::driver($courier);

    return (fn (mixed $value) => $this->mapStatus($value))->call($driver, $raw);
}

function fromText(string $courier, ?string $text): S
{
    $driver = BgCouriers::driver($courier);

    return (fn (?string $value) => static::statusFromText($value))->call($driver, $text);
}

it('maps every Econt status type', function (?string $raw, S $status) {
    expect(mapped('econt', $raw))->toBe($status);
})->with([
    ['prepared', S::Created],
    ['in_pickup_office', S::InTransit], ['instruction', S::InTransit], ['redirect', S::InTransit],
    ['in_delivery_courier', S::OutForDelivery],
    ['in_delivery_office', S::AtOffice],
    ['client', S::Delivered],
    ['first_try', S::FailedAttempt], ['second_try', S::FailedAttempt], ['failed_delivery', S::FailedAttempt],
    ['return', S::Returned], ['is_returning_to_sender', S::Returned], ['returned_to_sender', S::Returned],
    ['destroy', S::Cancelled],
    ['something_new', S::Unknown], [null, S::Unknown],
]);

it('maps every Speedy operation code', function (?int $raw, S $status) {
    expect(mapped('speedy', $raw))->toBe($status);
})->with([
    [148, S::Created],
    ...array_map(fn (int $code) => [$code, S::InTransit], [1, 2, 11, 21, 38, 39, 115, 116, 152, 176, 217]),
    [12, S::OutForDelivery],
    [134, S::AtOffice], [1134, S::AtOffice],
    [-14, S::Delivered],
    ...array_map(fn (int $code) => [$code, S::FailedAttempt], [44, 69, 136, 164, 169, 181, 190]),
    [111, S::Returned], [123, S::Returned], [124, S::Returned],
    [121, S::Cancelled], [128, S::Cancelled],
    [99999, S::Unknown], [null, S::Unknown],
]);

it('maps every BOX NOW parcel state', function (?string $raw, S $status) {
    expect(mapped('boxnow', $raw))->toBe($status);
})->with([
    ['new', S::Created],
    ['in-depot', S::InTransit], ['in-transit', S::InTransit], ['wait-for-load', S::InTransit],
    ['accepted-to-locker', S::InTransit], ['accepted-for-return', S::InTransit],
    ['final-destination', S::AtOffice],
    ['delivered', S::Delivered],
    ['returned', S::Returned], ['expired-return', S::Returned],
    ['canceled', S::Cancelled], ['cancelled', S::Cancelled], ['cancelled-return', S::Cancelled],
    ['lost', S::Unknown], [null, S::Unknown],
]);

it('maps Sameday statuses in Bulgarian, English and Romanian', function (array $row, S $status) {
    expect(mapped('sameday', $row))->toBe($status);
})->with([
    [['statusLabel' => 'AWB created'], S::Created],
    [['status' => 'Създадена товарителница'], S::Created],
    [['status' => 'Пратката е в транзит'], S::InTransit],
    [['statusLabel' => 'Out for delivery'], S::OutForDelivery],
    [['status' => 'В доставка'], S::OutForDelivery],
    [['status' => 'În livrare'], S::OutForDelivery],
    [['statusLabel' => 'Ready for pickup', 'statusState' => 'easybox'], S::AtOffice],
    [['statusLabel' => 'Delivered'], S::Delivered],
    [['status' => 'Доставена'], S::Delivered],
    [['status' => 'Livrat'], S::Delivered],
    [['statusLabel' => 'Delivery failed'], S::FailedAttempt],
    [['status' => 'Неуспешна доставка'], S::FailedAttempt],
    [['status' => 'Отказана от получателя'], S::Refused],
    [['statusLabel' => 'Returned to sender'], S::Returned],
    [['status' => 'Върната към подателя'], S::Returned],
    [['statusLabel' => 'Cancelled'], S::Cancelled],
    [['status' => 'Анулирана'], S::Cancelled],
    [[], S::Unknown],
]);

it('maps status names of couriers without codes (Express One, Evropat)', function (string $courier, ?string $text, S $status) {
    expect(fromText($courier, $text))->toBe($status);
})->with(['expressone', 'evropat'])->with([
    ['Създадена', S::Created],
    ['Регистрирана в системата', S::Created],
    ['Приета в склад', S::InTransit],
    ['В доставка', S::OutForDelivery],
    ['Out for delivery', S::OutForDelivery],
    ['Пристигнала в офис', S::AtOffice],
    ['Чака получаване в автомат', S::AtOffice],
    ['Доставена', S::Delivered],
    ['Delivered', S::Delivered],
    ['Неуспешен опит за доставка', S::FailedAttempt],
    ['Отказана от получател', S::Refused],
    ['Върната на подател', S::Returned],
    ['Анулирана', S::Cancelled],
    ['Отменена', S::Cancelled],
    ['', S::Unknown],
    [null, S::Unknown],
]);

it('marks only delivered, returned and cancelled as final', function () {
    expect(S::Delivered->isFinal())->toBeTrue()
        ->and(S::Returned->isFinal())->toBeTrue()
        ->and(S::Cancelled->isFinal())->toBeTrue()
        ->and(S::Refused->isFinal())->toBeFalse()
        ->and(S::AtOffice->isFinal())->toBeFalse();
});
