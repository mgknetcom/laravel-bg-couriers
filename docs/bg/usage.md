# Употреба

[English](../en/usage.md) | **Български**

[Съдържание](README.md)

## Избор на куриер

```php
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$courier = BgCouriers::driver('speedy');  // econt, speedy, boxnow, sameday, expressone, evropat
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
$courier->limits();                             // Limits: къде доставя, макс. тегло, брой и размер
$courier->cities('Русе');                       // list<City>
$courier->streets($cityId, 'Борисова');         // list<Street>, улици и квартали
$courier->offices($cityId);                     // list<Office> от тип офис
$courier->lockers($cityId);                     // list<Office> от тип автомат
$courier->quote($request);                      // Quote: priceCents, currency, expectedDelivery, разбивка
$shipment = $courier->createShipment($request); // Shipment: trackingNumber, parcelIds, price, labelUrl
$courier->label($shipment->trackingNumber, PaperSize::A6); // Label: contents (PDF), mimeType
$courier->labels(['1001', '1002'], PaperSize::A4);         // list<Label>
$courier->track($shipment->trackingNumber);     // list<TrackingEvent>, най-старото първо
$courier->cancel($shipment->trackingNumber);    // void, хвърля грешка, ако куриерът откаже
$courier->requestPickup($pickupRequest);        // Pickup: id, trackingNumbers, from, until
```

Всеки обект с данни е readonly клас и пази отговора на куриера в `$raw`, така че нищо не се губи, когато
ви трябва поле, специфично за куриера.

`TrackingEvent::$status` е едно от `created`, `in_transit`, `at_office`, `out_for_delivery`,
`delivered`, `failed_attempt`, `refused`, `returned`, `cancelled`, `unknown`. Оригиналният статус на
куриера е в `TrackingEvent::$code` и `$description`.

## Адреси и улици

Подавайте подробностите за сградата като отделни полета. Куриерите с отделни полета (Спиди) ги получават
така; останалите ги получават събрани като "бл. 5, вх. А, ет. 3, ап. 12".

```php
$street = $courier->streets($cityId, 'Борисова')[0];

new Address(
    cityName: 'Русе', postCode: '7000', cityId: $cityId,
    street: $street->name, streetId: $street->id, streetNo: '10',
    block: '5', entrance: 'А', floor: '3', apartment: '12', note: 'обадете се преди доставка',
);
```

За квартал (`StreetType::Quarter`) ползвайте `quarter` и `quarterId` вместо `street` и `streetId`.

## Пакети, наложен платеж и обявена стойност

- `parcels` е списък: по един `Parcel` за всеки пакет, всеки със свое тегло и по желание размер.
- `codAmountCents` е сумата на наложения платеж; `payer` казва кой плаща доставката (`Payer::Sender` или
  `Payer::Receiver`).
- `declaredValueCents` е обявената стойност (застраховка).
- Еконт: задайте `ECONT_CD_AGREEMENT` с вашето споразумение за изплащане на наложен платеж.

## Разбивка на цената

`Quote::$priceCents` е общата сума. До нея офертата може да носи и частите на цената, в центове и във
валутата на офертата. Част, която куриерът не дава, е null.

```php
$quote = $courier->quote($request);

$quote->delivery?->amountCents;     // самата доставка
$quote->codFee?->amountCents;       // такса за наложен платеж
$quote->insuranceFee?->amountCents; // такса за обявена стойност (застраховка)
$quote->vatCents;                   // ДДС в общата сума
$quote->hasBreakdown();             // false, когато куриерът дава само общата сума
```

Всяка част е `PriceLine`. Когато куриерът дава частта без ДДС заедно със ставката (Спиди),
`PriceLine::$vatPercent` съдържа ставката (`20.0` за 20%, `0.0` без ДДС), а `withVatCents()` дава
сумата с ДДС, сравнима с общата сума. Иначе `vatPercent` е null и сумата е точно както я дава
куриерът.

Частите не винаги дават общата сума: куриерите добавят надбавки (гориво, доставка до адрес) и
отстъпки, които не са тук. Те остават в `$raw`.

| Куриер | Доставка | Такса наложен платеж | Такса застраховка | ДДС | Ставка ДДС по части |
|---|:-:|:-:|:-:|:-:|:-:|
| Еконт | да | да | да | не | не |
| Спиди | да (базова цена) | да | да | да | да |
| Express One | да | не | да | да | не |
| Европът | да, когато основната му валута е EUR | да, също | да, също | не | не |
| Sameday | не | не | не | не | не |
| BOX NOW | няма API за цена | | | | |

Полетата, от които се взима всяка част, са описани на страницата на куриера.

## Етикети

`label()` връща един PDF. `labels()` връща етикетите на много пратки: Спиди ги печата в един PDF
(`Label::covers()` казва кои пратки има в него), а другите куриери връщат по един PDF за пратка. Пакетът
не слепва PDF файлове; направете го в приложението, ако ви трябва един файл (например с библиотека за
PDF), и пазете файловете сами.

## Заявка за куриер

```php
use Mgknetcom\BgCouriers\Data\PickupRequest;

$pickup = $courier->requestPickup(new PickupRequest(
    date: now()->addDay(),
    readyFrom: '13:00',
    readyUntil: '17:00',
    trackingNumbers: [$shipment->trackingNumber],
    parcels: 2,
    weightKg: 3.5,
    contact: Party::atAddress('Магазин ЕООД', '0888123456', $warehouseAddress),
));
```

Еконт изисква `contact` с адрес. Sameday няма отделна заявка: създаването на товарителницата вече
заявява взимането (`limits()->pickupWithShipment` е true, а `requestPickup()` обяснява това). Както
`createShipment()`, заявката за куриер се праща веднъж и не се повтаря.

## Ограничения

```php
$limits = BgCouriers::driver('boxnow')->limits();

$limits->delivers(Destination::Address); // false: само автомати
$limits->fits(new Parcel(5, 30, 40, 50)); // проверява тегло и размер
$limits->flatPrice;                       // true: няма API за цена, цената се задава в приложението
```

## Свежи списъци

`bg-couriers:sync` зарежда в кеша градовете, офисите и автоматите на всеки настроен куриер, така че
клиентът не чака списък за цялата страна. Пускайте го от планировчика, по-често от
`BG_COURIERS_CACHE_TTL`:

```php
// routes/console.php
Schedule::command('bg-couriers:sync')->dailyAt('04:00');
```

`php artisan bg-couriers:sync econt speedy` обновява само изброените куриери.

## Какво остава в приложението

Екраните за поръчка, картите, правилата за безплатна доставка, смяната на статуса на поръчката и
пазенето на PDF етикетите са решения на приложението, затова пакетът ги оставя на вас.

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
