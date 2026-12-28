# Usage

**English** | [Български](../bg/usage.md)

[Documentation index](README.md)

## Get a courier

```php
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$courier = BgCouriers::driver('speedy');  // econt, speedy, boxnow, sameday, expressone, evropat
$default = app(Courier::class);           // the BG_COURIERS_DEFAULT driver
```

## Build a request

Money is always in cents (EUR). Weight is in kilograms, sizes in centimetres.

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
    declaredValueCents: 2550,  // declared value / insurance
    payer: Payer::Receiver,    // who pays the delivery
    reference: 'ORDER-1001',
);
```

- Send to a locker with `Party::atLocker($name, $phone, $lockerId)`.
- City and office ids are courier specific, so take them from the same courier you ship with.
- Anything the common model does not cover goes into `options`. It is merged last into the courier
  request body: `new ShipmentRequest(..., options: ['shipmentType' => 'document'])`.

## Operations

```php
$courier->limits();                             // Limits: destinations, max weight, parcels and size
$courier->cities('Русе');                       // list<City>
$courier->streets($cityId, 'Борисова');         // list<Street>, streets and quarters
$courier->offices($cityId);                     // list<Office> of type office
$courier->lockers($cityId);                     // list<Office> of type locker
$courier->quote($request);                      // Quote: priceCents, currency, expectedDelivery, breakdown
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber, PaperSize::A6); // Label: contents (PDF bytes), mimeType
$courier->labels(['1001', '1002'], PaperSize::A4);         // list<Label>
$courier->track($shipment->trackingNumber);     // list<TrackingEvent>, oldest first
$courier->cancel($shipment->trackingNumber);    // void, throws if the courier refuses
$courier->requestPickup($pickupRequest);        // Pickup: id, trackingNumbers, from, until
```

Every data object is a readonly class and keeps the courier answer in `$raw`, so nothing is lost when
you need a courier specific field.

`TrackingEvent::$status` is one of `created`, `in_transit`, `at_office`, `out_for_delivery`,
`delivered`, `failed_attempt`, `refused`, `returned`, `cancelled`, `unknown`. The original courier
status is kept in `TrackingEvent::$code` and `$description`.

## Addresses and streets

Give the building details as separate fields. Couriers with separate fields (Speedy) get them as they
are; the others get them joined as "бл. 5, вх. А, ет. 3, ап. 12".

```php
$street = $courier->streets($cityId, 'Борисова')[0];

new Address(
    cityName: 'Русе', postCode: '7000', cityId: $cityId,
    street: $street->name, streetId: $street->id, streetNo: '10',
    block: '5', entrance: 'А', floor: '3', apartment: '12', note: 'call before delivery',
);
```

For a quarter (`StreetType::Quarter`) use `quarter` and `quarterId` instead of `street` and `streetId`.

## Parcels, cash on delivery and declared value

- `parcels` is a list: one `Parcel` per box, each with its own weight and optional size.
- `codAmountCents` is the cash on delivery amount; `payer` says who pays the delivery (`Payer::Sender`
  or `Payer::Receiver`).
- `declaredValueCents` is the declared value (insurance).
- Econt: set `ECONT_CD_AGREEMENT` to your cash on delivery pay-out agreement.

## Price breakdown

`Quote::$priceCents` is the total. Next to it a quote can carry the parts of the price, in cents and
in the currency of the quote. A part is null when the courier does not give it.

```php
$quote = $courier->quote($request);

$quote->delivery?->amountCents;     // the delivery service itself
$quote->codFee?->amountCents;       // the cash on delivery fee
$quote->insuranceFee?->amountCents; // the declared value (insurance) fee
$quote->vatCents;                   // the VAT in the total
$quote->hasBreakdown();             // false when the courier gives only the total
```

Each part is a `PriceLine`. When the courier gives a part before VAT together with its VAT rate
(Speedy), `PriceLine::$vatPercent` holds the rate (`20.0` for 20%, `0.0` for no VAT) and
`withVatCents()` gives the amount with VAT, on the same basis as the total. Otherwise `vatPercent` is
null and the amount is exactly as the courier sends it.

The parts do not always add up to the total: couriers add surcharges (fuel, address delivery) and
discounts that are not listed here. They stay in `$raw`.

| Courier | Delivery | Cash on delivery fee | Insurance fee | VAT | VAT rate per part |
|---|:-:|:-:|:-:|:-:|:-:|
| Econt | yes | yes | yes | no | no |
| Speedy | yes (base price) | yes | yes | yes | yes |
| Express One | yes | no | yes | yes | no |
| Evropat | yes, when its main currency is EUR | yes, same | yes, same | no | no |
| Sameday | no | no | no | no | no |
| BOX NOW | no price API | | | | |

See each courier page for the fields used.

## Labels

`label()` returns one PDF. `labels()` returns the labels of many shipments: Speedy prints them all in
one PDF (check `Label::covers()` to see which shipments it holds), the other couriers return one PDF per
shipment. The package does not merge PDFs; do that in your app if you need one file (for example with
a PDF library), and store the files yourself.

## Pickup requests

```php
use Mgknetcom\BgCouriers\Data\PickupRequest;

$pickup = $courier->requestPickup(new PickupRequest(
    date: now()->addDay(),
    readyFrom: '13:00',
    readyUntil: '17:00',
    trackingNumbers: [$shipment->trackingNumber],
    parcels: 2,
    weightKg: 3.5,
    contact: Party::atAddress('Shop Ltd', '0888123456', $warehouseAddress),
));
```

Econt needs the `contact` with an address. Sameday has no separate request: creating the AWB already
books the collection (`limits()->pickupWithShipment` is true and `requestPickup()` explains this).
Like `createShipment()`, a pickup request is sent once and never retried.

## Limits

```php
$limits = BgCouriers::driver('boxnow')->limits();

$limits->delivers(Destination::Address); // false: lockers only
$limits->fits(new Parcel(5, 30, 40, 50)); // checks weight and size
$limits->flatPrice;                       // true: no price API, set the price in your app
```

## Keeping lists fresh

`bg-couriers:sync` loads cities, offices and lockers of every configured courier into the cache, so a
customer never waits for a whole-country list. Run it from the scheduler, more often than
`BG_COURIERS_CACHE_TTL`:

```php
// routes/console.php
Schedule::command('bg-couriers:sync')->dailyAt('04:00');
```

`php artisan bg-couriers:sync econt speedy` syncs only the named couriers.

## What stays in your app

Checkout screens, maps, free shipping rules, order status changes and storing label PDFs are app
decisions, so the package leaves them to you.

`Office::$workingHours` is best effort, keyed `mon` to `sun` with values like `09:00-18:00`.

## Capability checks

Not every courier can do everything. Check before you call, or catch `UnsupportedOperation`:

```php
use Mgknetcom\BgCouriers\Enums\Capability;

if ($courier->supports(Capability::Quote)) {
    $price = $courier->quote($request)->priceCents;
}
```

## Raw calls

Each driver exposes an escape hatch for endpoints this package does not wrap. Credentials and error
handling are applied for you:

```php
BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => 41]);
BgCouriers::driver('speedy')->call('services', []);
BgCouriers::driver('boxnow')->get('api/v1/origins');
BgCouriers::driver('sameday')->get('api/client/services');
```

## Errors

All exceptions extend `Mgknetcom\BgCouriers\Exceptions\CourierException` and carry `$courier`,
`$status` (HTTP status) and `$courierCode`.

| Exception              | When |
|------------------------|------|
| `AuthenticationFailed` | wrong credentials, expired or disabled account |
| `ValidationFailed`     | the courier rejected the data; `$errors` holds field messages |
| `CourierUnavailable`   | timeout, network error or 5xx after retries; `$outcomeUnknown` is true for a write that may have gone through |
| `UnsupportedOperation` | the courier cannot do this operation |
| `MissingConfiguration` | a needed config value is empty |

Exception messages pass through a redactor: phone numbers become `***456`, email addresses become
`[email]`, and credentials are never part of a message. The package logs nothing by itself. The `$raw`
arrays do contain the courier answer, including names and phones, so do not log them as is.

## Adding your own courier

A driver is one class that implements `Contracts\Courier` (usually by extending `Drivers\AbstractDriver`).
You can register one from your app without changing this package:

```php
BgCouriers::extend('mycourier', fn ($app) => new App\Couriers\MyCourierDriver(...));
```
