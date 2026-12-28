# Laravel BG Couriers (beta)

**[English](#english)** | **[Български](#български)**

[![tests](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml/badge.svg)](https://github.com/mgknetcom/laravel-bg-couriers/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![Status: beta](https://img.shields.io/badge/status-beta-orange.svg)

> This package is in beta testing. The API may still change before 1.0.

## English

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

### Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Capabilities](#capabilities)
- [Courier notes](#courier-notes)
- [Errors](#errors)
- [Testing your app](#testing-your-app)
- [Getting test access](#getting-test-access)
- [Other couriers](#other-couriers)
- [Contributing](#contributing)

### Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

The package only uses Laravel's HTTP client. It does not require Guzzle directly, so it works with
whatever Guzzle version your Laravel install has (7 or 8).

### Installation

```bash
composer require mgknetcom/laravel-bg-couriers
php artisan vendor:publish --tag=bg-couriers-config
```

The service provider and the `BgCouriers` facade are discovered automatically.

### Configuration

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

### Usage

#### Build a request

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

#### Operations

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

#### Capability checks

Not every courier can do everything. Check before you call, or catch `UnsupportedOperation`:

```php
use Mgknetcom\BgCouriers\Enums\Capability;

if ($courier->supports(Capability::Quote)) {
    $price = $courier->quote($request)->priceCents;
}
```

#### Raw calls

Each driver exposes a small escape hatch for endpoints this package does not wrap. Credentials and
error handling are applied for you:

```php
BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => 41]);
BgCouriers::driver('speedy')->call('services', []);
BgCouriers::driver('boxnow')->get('api/v1/origins');
BgCouriers::driver('sameday')->get('api/client/services');
```

#### Caching

Offices, lockers and the Econt city list are cached with the Laravel cache for `bg-couriers.cache.ttl`
seconds (one day by default). Turn it off with `BG_COURIERS_CACHE=false`. Access tokens for BOX NOW
and Sameday are cached until they expire.

### Capabilities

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

### Courier notes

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

### Errors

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

### Testing your app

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

### Getting test access

| Courier | How to get a test account | Sandbox host |
|---------|---------------------------|--------------|
| Econt   | Nothing to request: the demo user and password are printed on the public [Econt API page](https://demo.econt.com/ee/services/). For production, use an e-Econt account or ask Econt's integration support (contact on the same page). | `demo.econt.com/ee/services` |
| Speedy  | Write to the API registration address at the top of the [Speedy Web API documentation](https://api.speedy.bg/web-api.html) with your name, company and direct phone. You get a test user on the normal host. | `api.speedy.bg/v1` |
| BOX NOW | Register the company with BOX NOW's integration support (see the [partner API manual](https://boxnow.bg/en/diy/eshops/api)). You get a client id, client secret and the API URL for stage. | `api-stage.boxnow.bg` |
| Sameday | Ask your Sameday Bulgaria account manager for API demo credentials, plus your pickup point, contact person and service ids. | `sameday-api-bg.demo.zitec.com` |

### Other couriers

**Evropat** and **CVC** have no public API documentation, so there is no driver yet. When docs are
available, a driver is one class that extends `Drivers\AbstractDriver`. You can also plug one in from your
app without changing this package:

```php
BgCouriers::extend('evropat', fn ($app) => new App\Couriers\EvropatDriver(...));
```

### Contributing

Issues and pull requests are welcome, especially recorded answers from real test accounts (with
personal data removed) to replace the hand written fixtures.

- Keep each change small and covered by a Pest test with `Http::fake` fixtures.
- Run `composer lint`, `composer analyse` and `composer test` before you open a pull request.
- Never commit credentials or real customer data. Use the `.env` file and the redactor.
- The Econt tests can also run against the public Econt demo:
  `BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration`
- Use a normal hyphen in text, never the long dash.

## Български

Пакет за Laravel, който говори с българските куриери през един общ интерфейс: **Еконт**, **Спиди**
(включително DPD България и Рапидо), **BOX NOW** и **Sameday**. Търсене на населени места, офиси и
автомати, цена, създаване на товарителница, етикет в PDF, проследяване и анулиране, с един и същ код
за всеки куриер.

> Пакетът е в бета тестване. Интерфейсът може да се промени преди версия 1.0.

```php
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$lockers  = BgCouriers::driver('boxnow')->lockers('1000');
$quote    = BgCouriers::driver('econt')->quote($request);   // $quote->priceCents === 421
$shipment = BgCouriers::driver('speedy')->createShipment($request);
$pdf      = BgCouriers::driver('speedy')->label($shipment->trackingNumber)->contents;
$events   = BgCouriers::driver('sameday')->track('4EMGBG1234567');
```

### Изисквания

- PHP 8.3, 8.4 или 8.5
- Laravel 12 или 13

Пакетът ползва само HTTP клиента на Laravel. Не изисква Guzzle директно, затова работи с версията на
Guzzle, която идва с вашия Laravel (7 или 8).

### Инсталиране

```bash
composer require mgknetcom/laravel-bg-couriers
php artisan vendor:publish --tag=bg-couriers-config
```

Доставчикът на услуги и фасадата `BgCouriers` се откриват автоматично.

### Настройки

Всичко е в `config/bg-couriers.php` и се чете от `.env`. Попълнете само куриерите, които ползвате.
Имената на променливите са същите като в английската част:

- **Еконт:** `ECONT_SANDBOX`, `ECONT_USERNAME`, `ECONT_PASSWORD`, `ECONT_SENDER_PAYMENT_METHOD`
  (`cash` или `credit` при договор). Тестовата среда е `demo.econt.com/ee/services`.
- **Спиди:** `SPEEDY_USERNAME`, `SPEEDY_PASSWORD`, по желание `SPEEDY_CLIENT_ID` (подател от вашия
  договор), `SPEEDY_SERVICE_ID` (505 е "Стандарт 24 часа"), `SPEEDY_PAPER_SIZE`. Спиди има един адрес;
  тестовите профили са отделни потребители на него.
- **BOX NOW:** `BOXNOW_SANDBOX`, `BOXNOW_CLIENT_ID`, `BOXNOW_CLIENT_SECRET`, `BOXNOW_ORIGIN_LOCATION_ID`
  (вашият склад от `/api/v1/origins`), `BOXNOW_SANDBOX_URL`, `BOXNOW_LIVE_URL`.
- **Sameday:** `SAMEDAY_SANDBOX`, `SAMEDAY_USERNAME`, `SAMEDAY_PASSWORD`, `SAMEDAY_PICKUP_POINT_ID`,
  `SAMEDAY_CONTACT_PERSON_ID`, `SAMEDAY_SERVICE_ID` (до адрес), `SAMEDAY_LOCKER_SERVICE_ID` (easybox),
  `SAMEDAY_PUDO_SERVICE_ID` (партньорски пункт).
- **Общи:** `BG_COURIERS_TIMEOUT` (секунди), `BG_COURIERS_LIST_TIMEOUT` (за големите списъци),
  `BG_COURIERS_RETRIES` (повтарят се само мрежови грешки и 5xx), `BG_COURIERS_CACHE_TTL`,
  `BG_COURIERS_CACHE_STORE`.

### Употреба

#### Заявка за пратка

Сумите винаги са в евроцентове. Теглото е в килограми, размерите в сантиметри.

```php
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Enums\Payer;

$request = new ShipmentRequest(
    sender:   Party::atOffice('Магазин ЕООД', '0888123456', officeId: '9035'),
    receiver: Party::atAddress('Иван Петров', '0888654321', new Address(
        cityName: 'Русе',
        postCode: '7000',
        street: 'ул. Александровска',
        streetNo: '1',
        cityId: '35',          // кодът на града при същия куриер, от cities()
    )),
    parcels: [new Parcel(weightKg: 1.5)],
    contents: 'Книги',
    codAmountCents: 2550,      // наложен платеж
    declaredValueCents: 2550,  // обявена стойност
    payer: Payer::Receiver,    // кой плаща доставката
    reference: 'ORDER-1001',
);
```

До автомат: `Party::atLocker($name, $phone, $lockerId)`. Кодовете на градове и офиси са различни при
всеки куриер, затова ги взимайте от същия куриер, с който изпращате.

Каквото общият модел не покрива, може да се подаде в `options`. То се слива последно в заявката към
куриера:

```php
new ShipmentRequest(..., options: ['shipmentType' => 'document']); // поле само за Еконт
```

#### Операции

```php
$courier = BgCouriers::driver('econt'); // или app(\Mgknetcom\BgCouriers\Contracts\Courier::class)

$courier->cities('Русе');                       // list<City>
$courier->offices($cityId);                     // list<Office> от тип офис
$courier->lockers($cityId);                     // list<Office> от тип автомат
$courier->quote($request);                      // Quote: priceCents, currency, expectedDelivery
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber);     // Label: contents (PDF), mimeType
$courier->track($shipment->trackingNumber);     // list<TrackingEvent>, най-старото първо
$courier->cancel($shipment->trackingNumber);    // void, хвърля грешка, ако куриерът откаже
```

Всеки обект с данни е readonly клас и пази отговора на куриера в `$raw`, така че нищо не се губи,
когато ви трябва поле, специфично за куриера.

`TrackingEvent::$status` е нормализиран статус (списъкът е в английската част). Оригиналният код на
куриера е в `TrackingEvent::$code`.

`Office::$workingHours` е по възможност попълнено, с ключове от `mon` до `sun` и стойности като
`09:00-18:00`.

#### Проверка на възможностите

Не всеки куриер може всичко. Проверете преди извикване или хванете `UnsupportedOperation`:

```php
use Mgknetcom\BgCouriers\Enums\Capability;

if ($courier->supports(Capability::Quote)) {
    $price = $courier->quote($request)->priceCents;
}
```

#### Директни заявки

Всеки драйвер дава достъп и до методи, които пакетът не покрива. Данните за вход и обработката на
грешки се добавят автоматично:

```php
BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => 41]);
BgCouriers::driver('speedy')->call('services', []);
BgCouriers::driver('boxnow')->get('api/v1/origins');
BgCouriers::driver('sameday')->get('api/client/services');
```

#### Кеш

Офисите, автоматите и списъкът с градове на Еконт се пазят в кеша на Laravel за
`bg-couriers.cache.ttl` секунди (по подразбиране едно денонощие). Изключва се с
`BG_COURIERS_CACHE=false`. Ключовете за достъп на BOX NOW и Sameday се пазят, докато изтекат.

### Възможности по куриер

| Операция            | Еконт | Спиди | BOX NOW | Sameday |
|---------------------|:-----:|:-----:|:-------:|:-------:|
| Населени места      |  да   |  да   |   не    |   да    |
| Офиси               |  да   |  да   |   не    | да (партньорски пунктове) |
| Автомати            | да (Еконтомат) | да (APT) | да | да (easybox) |
| Цена                |  да   |  да   |   не    |   да    |
| Създаване на пратка |  да   |  да   |   да    |   да    |
| Етикет PDF          |  да   |  да   |   да    |   да    |
| Проследяване        |  да   |  да   |   да    |   да    |
| Анулиране           |  да   |  да   |   да    |   да    |

### Бележки за куриерите

**Еконт.** JSON API на `ee.econt.com/services` (демо: `demo.econt.com/ee/services`), Basic вход.
Грешките идват с HTTP 517 и вложени съобщения; те се събират в `ValidationFailed::$errors` и не се
повтарят. Автоматите са офиси с `isAPS = true`. Етикетът е `pdfURL` от статуса на пратката.

**Спиди.** REST API v1 на `api.speedy.bg/v1`. DPD България и Рапидо вече са част от Спиди, затова
ползвайте този драйвер и за тях. Грешките обикновено идват с HTTP 200 и обект `error`; пътят до
грешното поле (`component`) става ключ в `ValidationFailed::$errors`. С `SPEEDY_CLIENT_ID` изпращате
като обект от договора си; иначе се подават името и телефонът на подателя. Услуга 505 е по
подразбиране; позволените за договора услуги се виждат с `call('services')`.

**BOX NOW.** Partner API v1, само автомати. Няма API за цена (цените са по договор) и няма списък с
населени места, затова `lockers()` филтрира по пощенски код или име на град. Получателят трябва да е
автомат. Телефоните се изпращат в международен формат (`+359...`), както изисква BOX NOW. Адресът на
API идва заедно с данните за достъп; по подразбиране са българските адреси за тест и за реална работа,
сменят се в `.env`.

**Sameday.** Същите адреси като официалния `sameday-courier/php-sdk`, на българските сървъри. Офисите
са партньорски пунктове (PUDO), а автоматите са easybox, и двете от `ooh-locations`, с филтър по име
на град или пощенски код. Трябват ви кодове на място за взимане, лице за контакт и услуги от профила.
Sameday позволява през API да плаща само клиентът, затова `Payer::Receiver` не се прилага. Официалният
SDK е добра алтернатива: [sameday-courier/php-sdk](https://github.com/sameday-courier/php-sdk). Този
пакет ползва собствен тънък клиент, за да имат всички куриери едни и същи HTTP клиент, повторения и
грешки.

### Грешки

Всички изключения наследяват `Mgknetcom\BgCouriers\Exceptions\CourierException` и носят `$courier`,
`$status` (HTTP статус) и `$courierCode`.

| Изключение             | Кога |
|------------------------|------|
| `AuthenticationFailed` | грешни данни за вход, изтекъл или спрян профил |
| `ValidationFailed`     | куриерът отказва данните; `$errors` съдържа съобщенията по полета |
| `CourierUnavailable`   | изтекло време, мрежова грешка или 5xx след повторенията |
| `UnsupportedOperation` | куриерът не поддържа операцията |
| `MissingConfiguration` | липсва нужна настройка |

Съобщенията минават през филтър: телефоните стават `***456`, имейлите стават `[email]`, а данните за
вход никога не влизат в съобщение. Пакетът сам не записва нищо в логовете. Масивите `$raw` съдържат
отговора на куриера, включително имена и телефони; не ги записвайте в логове както са.

### Тестове на приложението

Ползвайте фалшивия куриер. Той отговаря от паметта и записва какво сте изпратили; не прави HTTP заявки.

```php
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$fake = BgCouriers::fake()->withQuote(650)->withOffices([...]);

// изпълнете кода, който вика BgCouriers::driver('econt')->createShipment(...)

$fake->assertShipmentCreated(fn (ShipmentRequest $r, string $courier) => $courier === 'econt' && $r->codAmountCents === 2500);
$fake->assertCancelled('FAKE00000001');
$fake->failNextWith(new \Mgknetcom\BgCouriers\Exceptions\CourierUnavailable('econt', 'down'));
```

### Тестов достъп

| Куриер  | Как се взема тестов профил | Тестов адрес |
|---------|----------------------------|--------------|
| Еконт   | Не се иска нищо: демо потребителят и паролата са на публичната [страница на Econt API](https://demo.econt.com/ee/services/). За реална работа се ползва профил в e-Econt или се пише на поддръжката за интеграции (контакт на същата страница). | `demo.econt.com/ee/services` |
| Спиди   | Пише се на адреса за регистрация в началото на [документацията на Speedy Web API](https://api.speedy.bg/web-api.html) с име, фирма и пряк телефон. Получавате тестов потребител на основния адрес. | `api.speedy.bg/v1` |
| BOX NOW | Фирмата се регистрира при поддръжката за интеграции на BOX NOW (вижте [ръководството за партньорския API](https://boxnow.bg/en/diy/eshops/api)). Получавате client id, client secret и адрес на тестовия API. | `api-stage.boxnow.bg` |
| Sameday | Поискайте от търговския си представител в Sameday България демо достъп до API, както и кодовете на мястото за взимане, лицето за контакт и услугите. | `sameday-api-bg.demo.zitec.com` |

### Други куриери

**Европът** и **CVC** нямат публична документация на API, затова още няма драйвер. Когато има
документация, драйверът е един клас, който наследява `Drivers\AbstractDriver`. Можете да добавите
куриер и от приложението си, без да променяте пакета:

```php
BgCouriers::extend('evropat', fn ($app) => new App\Couriers\EvropatDriver(...));
```

### Принос

Добре дошли са въпроси и pull request-и, особено записани отговори от реални тестови профили (без
лични данни), които да заменят ръчно написаните примерни отговори.

- Всяка промяна да е малка и покрита с тест на Pest с `Http::fake` и примерни отговори.
- Пуснете `composer lint`, `composer analyse` и `composer test` преди pull request.
- Не качвайте данни за вход и реални клиентски данни. Ползвайте `.env` и филтъра за лични данни.
- Тестовете за Еконт могат да се пуснат и срещу публичното демо:
  `BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration`
- Ползвайте обикновено тире в текста, никога дългото.

## License

MIT. See [LICENSE](LICENSE).
