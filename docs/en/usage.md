# Usage

**English** | [Български](../bg/usage.md)

[Documentation index](README.md)

## Get a courier

```php
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$courier = BgCouriers::driver('speedy');  // econt, speedy, boxnow, sameday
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
$courier->cities('Русе');                       // list<City>
$courier->offices($cityId);                     // list<Office> of type office
$courier->lockers($cityId);                     // list<Office> of type locker
$courier->quote($request);                      // Quote: priceCents, currency, expectedDelivery
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber);     // Label: contents (PDF bytes), mimeType
$courier->track($shipment->trackingNumber);     // list<TrackingEvent>, oldest first
$courier->cancel($shipment->trackingNumber);    // void, throws if the courier refuses
```

Every data object is a readonly class and keeps the courier answer in `$raw`, so nothing is lost when
you need a courier specific field.

`TrackingEvent::$status` is one of `created`, `in_transit`, `out_for_delivery`, `ready_for_pickup`,
`delivered`, `failed_attempt`, `returned`, `cancelled`, `unknown`. The original courier code is kept in
`TrackingEvent::$code`.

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
