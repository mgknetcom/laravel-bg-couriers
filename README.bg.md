# Laravel BG Couriers (бета)

[English](README.md) | **Български**

[![tests](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml/badge.svg)](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![Status: beta](https://img.shields.io/badge/status-beta-orange.svg)

> Пакетът е в бета тестване. Интерфейсът може да се промени преди версия 1.0.

Един интерфейс в Laravel за българските куриери: търсене на населени места, офиси и автомати, цена,
създаване на пратка, етикет, проследяване и анулиране, с един и същ код за всеки куриер.

## Инсталиране

Изисква PHP от 8.3 до 8.5 и Laravel 12 (12.25 или по-нов) или 13.

```bash
composer require mgknetcom/laravel-bg-couriers
php artisan vendor:publish --tag=bg-couriers-config
```

## Минимални настройки

```dotenv
BG_COURIERS_DEFAULT=econt
ECONT_SANDBOX=true
ECONT_USERNAME=your-user
ECONT_PASSWORD=your-password
```

Всеки куриер има свои ключове, вижте [Настройки](docs/bg/configuration.md).

## Употреба

```php
use Mgknetcom\BgCouriers\Data\{Parcel, Party, ShipmentRequest};
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$econt = BgCouriers::driver('econt');
$office = $econt->offices($econt->cities('Русе')[0]->id)[0];

$request = new ShipmentRequest(
    sender: Party::atOffice('Магазин ЕООД', '0888123456', officeId: '1127'),
    receiver: Party::atOffice('Иван Петров', '0888654321', officeId: $office->id),
    parcels: [new Parcel(weightKg: 1.5)],
    codAmountCents: 2550,
);

$quote = $econt->quote($request);  // priceCents, а също delivery, codFee, insuranceFee, vatCents
$shipment = $econt->createShipment($request);
$pdf = $econt->label($shipment->trackingNumber)->contents;
```

## Куриери

| Операция | [Еконт](docs/bg/couriers/econt.md) | [Спиди](docs/bg/couriers/speedy.md) | [BOX NOW](docs/bg/couriers/boxnow.md) | [Sameday](docs/bg/couriers/sameday.md) | [Express One](docs/bg/couriers/expressone.md) | [Европът](docs/bg/couriers/evropat.md) |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| Населени места | да | да | не | да | да | да |
| Улици | да | да | не | не | да | да |
| Офиси | да | да | не | да | да | да |
| Автомати | да | да | да | да | да | не |
| Цена | да | да | не | да | да | да |
| Разбивка на цената | доставка, такси | доставка, такси, ДДС | не | не | доставка, застраховка, ДДС | доставка, такси |
| Създаване на пратка | да | да | да | да | да | да |
| Етикет PDF | да | да | да | да | да | да |
| Проследяване | да | да | да | да | да | да |
| Анулиране | да | да | да | да | да | да |
| Заявка за куриер | да | да | не | с пратката | да | да |

Разбивката на цената е описана в [Употреба](docs/bg/usage.md#разбивка-на-цената). Драйверът за Спиди покрива и DPD България и Рапидо. Други куриери: вижте [Pigeon Express и останалите](docs/bg/couriers/others.md).

## Документация

- [Съдържание на документацията](docs/bg/README.md)
- [Настройки](docs/bg/configuration.md)
- [Употреба](docs/bg/usage.md)
- [Тестове](docs/bg/testing.md)
- [Принос](docs/bg/contributing.md)

## Лиценз

MIT. Вижте [LICENSE](LICENSE).
