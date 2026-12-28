# Laravel BG Couriers

[![tests](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml/badge.svg)](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

One Laravel API for the Bulgarian couriers: **Econt**, **Speedy** (with DPD Bulgaria and Rapido), **BOX NOW** and **Sameday**.
Search cities, list offices and lockers, get a price, create a shipment, download the label, track it and cancel it, with the same code for every courier.

```php
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$lockers  = BgCouriers::driver('boxnow')->lockers('1000');
$quote    = BgCouriers::driver('econt')->quote($request);   // $quote->priceCents === 421
$shipment = BgCouriers::driver('speedy')->createShipment($request);
$pdf      = BgCouriers::driver('speedy')->label($shipment->trackingNumber)->contents;
$events   = BgCouriers::driver('sameday')->track('4EMGBG1234567');
```

> Status: early (0.x). The Econt driver is checked against the live Econt demo. Speedy, BOX NOW and Sameday
> are built from their official documentation and tested with recorded fixtures; they still need a run
> against a real test account. See [What is verified](#what-is-verified).

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Capabilities](#capabilities)
- [Courier notes](#courier-notes)
- [Errors](#errors)
- [Testing your app](#testing-your-app)
- [Getting test access](#getting-test-access)
- [What is verified](#what-is-verified)
- [Other couriers](#other-couriers)
- [На български](#на-български)
- [Contributing](#contributing)

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

The package only uses Laravel's HTTP client. It does not require Guzzle directly, so it works with
whatever Guzzle version your Laravel install has (7 or 8).

## Installation

```bash
composer require mgknetcom/laravel-bg-couriers
php artisan vendor:publish --tag=bg-couriers-config
```

The service provider and the `BgCouriers` facade are discovered automatically.

## Configuration

Everything lives in `config/bg-couriers.php` and reads from `.env`. Only fill in the couriers you use.

```dotenv
BG_COURIERS_DEFAULT=econt

# Econt (sandbox uses demo.econt.com)
ECONT_SANDBOX=true
ECONT_USERNAME=
ECONT_PASSWORD=
ECONT_SENDER_PAYMENT_METHOD=cash   # or "credit" with a contract

# Speedy (one host; test accounts are separate users)
SPEEDY_USERNAME=
SPEEDY_PASSWORD=
SPEEDY_CLIENT_ID=                  # optional: send as this contract client
SPEEDY_SERVICE_ID=505              # 505 = Standard 24 hours
SPEEDY_PAPER_SIZE=A6

# BOX NOW (OAuth2 client credentials)
BOXNOW_SANDBOX=true
BOXNOW_CLIENT_ID=
BOXNOW_CLIENT_SECRET=
BOXNOW_ORIGIN_LOCATION_ID=         # your warehouse id from /api/v1/origins
BOXNOW_SANDBOX_URL=https://api-stage.boxnow.bg
BOXNOW_LIVE_URL=https://api-production.boxnow.bg

# Sameday (sandbox uses sameday-api-bg.demo.zitec.com)
SAMEDAY_SANDBOX=true
SAMEDAY_USERNAME=
SAMEDAY_PASSWORD=
SAMEDAY_PICKUP_POINT_ID=
SAMEDAY_CONTACT_PERSON_ID=
SAMEDAY_SERVICE_ID=                # door delivery
SAMEDAY_LOCKER_SERVICE_ID=         # easybox
SAMEDAY_PUDO_SERVICE_ID=           # PUDO point

# Shared
BG_COURIERS_TIMEOUT=20
BG_COURIERS_LIST_TIMEOUT=120         # whole-country lists (Econt cities and offices)
BG_COURIERS_RETRIES=2              # only network errors and 5xx are retried
BG_COURIERS_CACHE_TTL=86400        # offices, lockers and city lists
BG_COURIERS_CACHE_STORE=           # null = default cache store
```

## Usage

### Build a request

Money is always in cents and in EUR. Weight is in kilograms, sizes in centimetres.

```php
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Payer;

$request = new ShipmentRequest(
    sender:   Party::atOffice('Shop Ltd', '0888123456', officeId: '9035'),
    receiver: Party::atAddress('Ivan Petrov', '0888654321', new Address(
        cityName: 'Ruse',
        postCode: '7000',
        street: 'Aleksandrovska',
        streetNo: '1',
        cityId: '35',          // the courier's own city id, from cities()
    )),
    parcels: [new Parcel(weightKg: 1.5)],
    contents: 'Books',
    codAmountCents: 2550,      // cash on delivery
    declaredValueCents: 2550,
    payer: Payer::Receiver,
    reference: 'ORDER-1001',
);
```

Send to a locker with `Party::atLocker($name, $phone, $lockerId)`. City and office ids are courier
specific, so take them from the same courier you ship with.

Anything the common model does not cover can go into `options`. It is merged last into the courier
request body:

```php
new ShipmentRequest(..., options: ['shipmentType' => 'document']); // Econt specific field
```

### Operations

```php
$courier = BgCouriers::driver('econt'); // or app(\Mgknetcom\BgCouriers\Contracts\Courier::class)

$courier->cities('Русе');                     // list<City>
$courier->offices($cityId);                   // list<Office> of type office
$courier->lockers($cityId);                   // list<Office> of type locker
$courier->quote($request);                    // Quote: priceCents, currency, expectedDelivery
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber);   // Label: contents (PDF bytes), mimeType
$courier->track($shipment->trackingNumber);   // list<TrackingEvent>, oldest first
$courier->cancel($shipment->trackingNumber);  // void, throws if the courier refuses
```

Every DTO is a readonly class and keeps the courier answer in `$raw`, so nothing is lost when you need
a courier specific field.

`TrackingEvent::$status` is one of `created`, `in_transit`, `out_for_delivery`, `ready_for_pickup`,
`delivered`, `failed_attempt`, `returned`, `cancelled`, `unknown`. The original courier code is kept in
`TrackingEvent::$code`.

`Office::$workingHours` is best effort, keyed `mon` to `sun` with values like `09:00-18:00`.

### Capability checks

Not every courier can do everything. Check before you call, or catch `UnsupportedOperation`:

```php
use Mgknetcom\BgCouriers\Enums\Capability;

if ($courier->supports(Capability::Quote)) {
    $price = $courier->quote($request)->priceCents;
}
```

### Raw calls

Each driver exposes a small escape hatch for endpoints this package does not wrap. Credentials and
error handling are applied for you:

```php
BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => 41]);
BgCouriers::driver('speedy')->call('services', []);
BgCouriers::driver('boxnow')->get('api/v1/origins');
BgCouriers::driver('sameday')->get('api/client/services');
```

### Caching

Offices, lockers and the Econt city list are cached with the Laravel cache for `bg-couriers.cache.ttl`
seconds (one day by default). Turn it off with `BG_COURIERS_CACHE=false`. Access tokens for BOX NOW
and Sameday are cached until they expire.

## Capabilities

| Operation        | Econt | Speedy | BOX NOW | Sameday |
|------------------|:-----:|:------:|:-------:|:-------:|
| Cities           |  yes  |  yes   |   no    |   yes   |
| Offices          |  yes  |  yes   |   no    | yes (PUDO) |
| Lockers          | yes (Econtomat) | yes (APT) | yes | yes (easybox) |
| Quote            |  yes  |  yes   |   no    |   yes   |
| Create shipment  |  yes  |  yes   |   yes   |   yes   |
| Label PDF        |  yes  |  yes   |   yes   |   yes   |
| Tracking         |  yes  |  yes   |   yes   |   yes   |
| Cancel           |  yes  |  yes   |   yes   |   yes   |

## Courier notes

**Econt.** JSON API at `ee.econt.com/services` (demo: `demo.econt.com/ee/services`), Basic auth.
Business errors come back as HTTP 517 with nested messages; they are flattened into
`ValidationFailed::$errors` and never retried. Lockers are offices with `isAPS = true`. The label is the
`pdfURL` from the shipment status.

**Speedy.** REST API v1 at `api.speedy.bg/v1`. DPD Bulgaria and Rapido are part of Speedy now, so use this
driver for them. Errors usually come with HTTP 200 and an `error` object; the JSON path of the bad field
(`component`) becomes the key in `ValidationFailed::$errors`. Set `SPEEDY_CLIENT_ID` to send as a client
object of your contract; otherwise name and phone of the sender are sent. Service 505 is the default;
check the services your contract allows with `call('services')`.

**BOX NOW.** Partner API v1, lockers only. There is no price API (prices are in your contract) and no
city list, so `lockers()` takes a post code or a city name as the filter. The receiver must be a locker.
Phone numbers are sent in international format (`+359...`), as BOX NOW requires. The API host comes with
your credentials; the defaults are the Bulgarian stage and production hosts, override them in `.env` if
yours differ.

**Sameday.** Same endpoints as the official `sameday-courier/php-sdk`, on the Bulgarian hosts. Offices are
PUDO partner points and lockers are easybox, both from `ooh-locations`, filtered by city name or post code.
You need a pickup point id, a contact person id and service ids from your account. Sameday only lets the
client pay over the API, so `Payer::Receiver` is not applied. If you prefer the official SDK, it is a fine
alternative: [sameday-courier/php-sdk](https://github.com/sameday-courier/php-sdk). This package uses its
own thin client so all couriers share the same HTTP client, retries and errors.

## Errors

All exceptions extend `Mgknetcom\BgCouriers\Exceptions\CourierException` and carry `$courier`,
`$status` (HTTP status) and `$courierCode`.

| Exception              | When |
|------------------------|------|
| `AuthenticationFailed` | wrong credentials, expired or disabled account |
| `ValidationFailed`     | the courier rejected the data; `$errors` holds field messages |
| `CourierUnavailable`   | timeout, network error or 5xx after retries |
| `UnsupportedOperation` | the courier cannot do this operation |
| `MissingConfiguration` | a needed config value is empty |

Exception messages are passed through a redactor: phone numbers become `***456`, email addresses become
`[email]`, and credentials are never part of a message. The package does not log anything by itself.
The `$raw` arrays on DTOs do contain the courier answer, including names and phones; do not log them as is.

## Testing your app

Use the fake courier. It answers from memory and records what you sent; no HTTP request is made.

```php
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$fake = BgCouriers::fake()->withQuote(650)->withOffices([...]);

// run your code that calls BgCouriers::driver('econt')->createShipment(...)

$fake->assertShipmentCreated(fn (ShipmentRequest $r, string $courier) => $courier === 'econt' && $r->codAmountCents === 2500);
$fake->assertCancelled('FAKE00000001');
$fake->failNextWith(new \Mgknetcom\BgCouriers\Exceptions\CourierUnavailable('econt', 'down'));
```

## Getting test access

| Courier | How to get a test account | Sandbox host |
|---------|---------------------------|--------------|
| Econt   | Nothing to request: the demo user and password are printed on the public [Econt API page](https://demo.econt.com/ee/services/). For production, use an e-Econt account or ask Econt's integration support (contact on the same page). | `demo.econt.com/ee/services` |
| Speedy  | Write to the API registration address at the top of the [Speedy Web API documentation](https://api.speedy.bg/web-api.html) with your name, company and direct phone. You get a test user on the normal host. | `api.speedy.bg/v1` |
| BOX NOW | Register the company with BOX NOW's integration support (see the [partner API manual](https://boxnow.bg/en/diy/eshops/api)). You get a client id, client secret and the API URL for stage. | `api-stage.boxnow.bg` |
| Sameday | Ask your Sameday Bulgaria account manager for API demo credentials, plus your pickup point, contact person and service ids. | `sameday-api-bg.demo.zitec.com` |

## What is verified

| Courier | How it is tested |
|---------|------------------|
| Econt   | Fixtures recorded from the public demo, plus an opt-in integration test that runs cities, offices, quote, create, label, track, cancel and error handling against `demo.econt.com`. |
| Speedy  | Fixtures written from the official field tables. Not yet run against a real account. |
| BOX NOW | Fixtures from the official manual (v1.69). Not yet run against stage. |
| Sameday | Fixtures from the response fields the official SDK reads. Not yet run against the demo host. Tracking status mapping is by status text, because there is no public list of status ids. |

Run the Econt demo tests yourself:

```bash
BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration
```

## Other couriers

**Evropat** and **CVC** have no public API documentation, so there is no driver yet. When docs are
available, a driver is one class that extends `Drivers\AbstractDriver`. You can also plug one in from your
app without changing this package:

```php
BgCouriers::extend('evropat', fn ($app) => new App\Couriers\EvropatDriver(...));
```

## На български

Пакет за Laravel, който говори с българските куриери през един общ интерфейс: **Еконт**, **Спиди**
(включително DPD България и Рапидо), **BOX NOW** и **Sameday**. Търсене на населени места, офиси и
автомати, цена, създаване на товарителница, етикет в PDF, проследяване и анулиране.

- Сумите са в евроцентове (`codAmountCents`, `priceCents`), теглото в килограми.
- Проверявайте с `supports(Capability::...)` дали куриерът поддържа операцията. BOX NOW няма цена и
  списък с населени места, само автомати.
- Грешките са типизирани (`ValidationFailed`, `AuthenticationFailed`, `CourierUnavailable`), а
  телефоните и имейлите се скриват от съобщенията.
- Еконт е проверен срещу публичното демо. Спиди, BOX NOW и Sameday чакат тестови профили.
- За тестове на приложението ползвайте `BgCouriers::fake()`.

Как се взема тестов достъп от всеки куриер е описано в [Getting test access](#getting-test-access).

## Contributing

Issues and pull requests are welcome, especially recorded answers from real test accounts (with
personal data removed) to replace the hand written fixtures.

- Keep each change small and covered by a Pest test with `Http::fake` fixtures.
- Run `composer lint`, `composer analyse` and `composer test` before you open a pull request.
- Never commit credentials or real customer data. Use the `.env` file and the redactor.
- Use a normal hyphen in text, never the long dash.

## License

MIT. See [LICENSE](LICENSE).
