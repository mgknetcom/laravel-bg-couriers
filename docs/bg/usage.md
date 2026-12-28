# Употреба

[English](../en/usage.md) | **Български**

[Съдържание](README.md)

## Избор на куриер

```php
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$courier = BgCouriers::driver('speedy');  // econt, speedy, boxnow, sameday
$default = app(Courier::class);           // драйверът от BG_COURIERS_DEFAULT
```

## Заявка за пратка

Сумите винаги са в центове (евро). Теглото е в килограми, размерите в сантиметри.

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

- До автомат: `Party::atLocker($name, $phone, $lockerId)`.
- Кодовете на градове и офиси са различни при всеки куриер, затова ги взимайте от същия куриер, с който
  изпращате.
- Каквото общият модел не покрива, се подава в `options`. То се слива последно в заявката към куриера:
  `new ShipmentRequest(..., options: ['shipmentType' => 'document'])`.

## Операции

```php
$courier->cities('Русе');                       // list<City>
$courier->offices($cityId);                     // list<Office> от тип офис
$courier->lockers($cityId);                     // list<Office> от тип автомат
$courier->quote($request);                      // Quote: priceCents, currency, expectedDelivery
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber);     // Label: contents (PDF), mimeType
$courier->track($shipment->trackingNumber);     // list<TrackingEvent>, най-старото първо
$courier->cancel($shipment->trackingNumber);    // void, хвърля грешка, ако куриерът откаже
```

Всеки обект с данни е readonly клас и пази отговора на куриера в `$raw`, така че нищо не се губи, когато
ви трябва поле, специфично за куриера.

`TrackingEvent::$status` е едно от `created`, `in_transit`, `out_for_delivery`, `ready_for_pickup`,
`delivered`, `failed_attempt`, `returned`, `cancelled`, `unknown`. Оригиналният код на куриера е в
`TrackingEvent::$code`.

`Office::$workingHours` е попълнено по възможност, с ключове от `mon` до `sun` и стойности като
`09:00-18:00`.

## Проверка на възможностите

Не всеки куриер може всичко. Проверете преди извикване или хванете `UnsupportedOperation`:

```php
use Mgknetcom\BgCouriers\Enums\Capability;

if ($courier->supports(Capability::Quote)) {
    $price = $courier->quote($request)->priceCents;
}
```

## Директни заявки

Всеки драйвер дава достъп до методи, които пакетът не покрива. Данните за вход и обработката на грешки
се добавят автоматично:

```php
BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => 41]);
BgCouriers::driver('speedy')->call('services', []);
BgCouriers::driver('boxnow')->get('api/v1/origins');
BgCouriers::driver('sameday')->get('api/client/services');
```

## Грешки

Всички изключения наследяват `Mgknetcom\BgCouriers\Exceptions\CourierException` и носят `$courier`,
`$status` (HTTP статус) и `$courierCode`.

| Изключение             | Кога |
|------------------------|------|
| `AuthenticationFailed` | грешни данни за вход, изтекъл или спрян профил |
| `ValidationFailed`     | куриерът отказва данните; `$errors` съдържа съобщенията по полета |
| `CourierUnavailable`   | изтекло време, мрежова грешка или 5xx след повторенията; `$outcomeUnknown` е true за запис, който може да е минал |
| `UnsupportedOperation` | куриерът не поддържа операцията |
| `MissingConfiguration` | липсва нужна настройка |

Съобщенията минават през филтър: телефоните стават `***456`, имейлите стават `[email]`, а данните за
вход никога не влизат в съобщение. Пакетът сам не записва нищо в логовете. Масивите `$raw` съдържат
отговора на куриера, включително имена и телефони, затова не ги записвайте в логове както са.

## Собствен куриер

Драйверът е един клас, който изпълнява `Contracts\Courier` (обикновено наследява `Drivers\AbstractDriver`).
Можете да го добавите от приложението си, без да променяте пакета:

```php
BgCouriers::extend('mycourier', fn ($app) => new App\Couriers\MyCourierDriver(...));
```
