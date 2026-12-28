# Laravel BG Couriers (beta)

**English** | [Български](README.bg.md)

[![tests](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml/badge.svg)](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![Status: beta](https://img.shields.io/badge/status-beta-orange.svg)

> This package is in beta testing. The API may still change before 1.0.

One Laravel API for the Bulgarian couriers: search cities, offices and lockers, get a price, create a
shipment, download the label, track it and cancel it, with the same code for every courier.

## Install

Requires PHP 8.3 to 8.5 and Laravel 12 (12.25 or newer) or 13.

```bash
composer require mgknetcom/laravel-bg-couriers
php artisan vendor:publish --tag=bg-couriers-config
```

## Minimal config

```dotenv
BG_COURIERS_DEFAULT=econt
ECONT_SANDBOX=true
ECONT_USERNAME=your-user
ECONT_PASSWORD=your-password
```

Each courier has its own keys, see [Configuration](docs/en/configuration.md).

## Usage

```php
use Mgknetcom\BgCouriers\Data\{Parcel, Party, ShipmentRequest};
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$econt = BgCouriers::driver('econt');
$office = $econt->offices($econt->cities('Русе')[0]->id)[0];

$request = new ShipmentRequest(
    sender: Party::atOffice('Shop Ltd', '0888123456', officeId: '1127'),
    receiver: Party::atOffice('Ivan Petrov', '0888654321', officeId: $office->id),
    parcels: [new Parcel(weightKg: 1.5)],
    codAmountCents: 2550,
);

$quote = $econt->quote($request);  // priceCents, plus delivery, codFee, insuranceFee, vatCents
$shipment = $econt->createShipment($request);
$pdf = $econt->label($shipment->trackingNumber)->contents;
```

## Couriers

| Operation | [Econt](docs/en/couriers/econt.md) | [Speedy](docs/en/couriers/speedy.md) | [BOX NOW](docs/en/couriers/boxnow.md) | [Sameday](docs/en/couriers/sameday.md) | [Express One](docs/en/couriers/expressone.md) | [Evropat](docs/en/couriers/evropat.md) |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| Cities | yes | yes | no | yes | yes | yes |
| Streets | yes | yes | no | no | yes | yes |
| Offices | yes | yes | no | yes | yes | yes |
| Lockers | yes | yes | yes | yes | yes | no |
| Quote | yes | yes | no | yes | yes | yes |
| Price breakdown | delivery, fees | delivery, fees, VAT | no | no | delivery, insurance, VAT | delivery, fees |
| Create shipment | yes | yes | yes | yes | yes | yes |
| Label PDF | yes | yes | yes | yes | yes | yes |
| Tracking | yes | yes | yes | yes | yes | yes |
| Cancel | yes | yes | yes | yes | yes | yes |
| Pickup request | yes | yes | no | with the shipment | yes | yes |

The price breakdown is described in [Usage](docs/en/usage.md#price-breakdown). Speedy also covers DPD Bulgaria and Rapido. Other couriers: see [Pigeon Express and the rest](docs/en/couriers/others.md).

## Documentation

- [Documentation index](docs/en/README.md)
- [Configuration](docs/en/configuration.md)
- [Usage](docs/en/usage.md)
- [Testing](docs/en/testing.md)
- [Contributing](docs/en/contributing.md)

## License

MIT. See [LICENSE](LICENSE).
