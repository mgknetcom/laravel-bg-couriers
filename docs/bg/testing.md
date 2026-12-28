# Тестове

[English](../en/testing.md) | **Български**

[Съдържание](README.md)

## Тестове на приложението: фалшивият куриер

`BgCouriers::fake()` заменя всички драйвери с един куриер в паметта. Той не прави HTTP заявки и записва
какво сте изпратили.

```php
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$fake = BgCouriers::fake()->withQuote(650)->withOffices([...]);

// изпълнете кода, който вика BgCouriers::driver('econt')->createShipment(...)

$fake->assertShipmentCreated(fn (ShipmentRequest $r, string $courier) => $courier === 'econt' && $r->codAmountCents === 2500);
$fake->assertCancelled('FAKE00000001');
$fake->assertNothingCreated();
$fake->failNextWith(new CourierUnavailable('econt', 'down'));
```

Други методи: `withCapabilities()`, `withCities()`, `withTracking()`. Номерата на пратките са от вида
`FAKE00000001`.

## Тестовете на пакета

```bash
composer test       # Pest, без мрежа
composer lint       # Pint
composer analyse    # Larastan, най-строгото ниво
```

Всеки драйвер се тества с `Http::fake` и примерни JSON отговори в `tests/Fixtures/<куриер>`. Отговорите
за Еконт са записани от публичното демо на Еконт (личните данни са заменени). Отговорите за другите
куриери са написани ръчно по тяхната документация на API; във всяка папка има README, което го казва.
Записани отговори от реални тестови профили са добре дошли като pull request.

## Тестове срещу демо средата (по желание)

Тестовете за Еконт могат да се пуснат и срещу публичното демо на Еконт. Те се пропускат, освен ако не
ги включите:

```bash
BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration
```

`ECONT_DEMO_USERNAME` и `ECONT_DEMO_PASSWORD` заменят публичния демо вход. В CI същите тестове се
пускат само ръчно, с параметъра `econt_demo`.
