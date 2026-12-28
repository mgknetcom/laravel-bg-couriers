# Еконт

[English](../../en/couriers/econt.md) | **Български**

[Съдържание](../README.md)

Име на драйвера: `econt`. JSON API на `ee.econt.com/services`, демо на `demo.econt.com/ee/services`, Basic вход.

## Възможности

Населени места, офиси, автомати (Еконтомат), цена, създаване на пратка, етикет PDF, проследяване, анулиране.

## Настройки

```dotenv
ECONT_SANDBOX=true                 # true = demo.econt.com
ECONT_USERNAME=
ECONT_PASSWORD=
ECONT_SENDER_PAYMENT_METHOD=cash   # или "credit" при договор
```

## Бележки

- Грешките идват с HTTP 517 и вложени съобщения. Те се събират в `ValidationFailed::$errors` и не се
  повтарят.
- Списъкът с градове и офиси за цялата страна се зарежда веднъж и се пази в кеша; `cities()` и
  `offices()` филтрират локално. Първото извикване може да отнеме време, затова за него важи
  `BG_COURIERS_LIST_TIMEOUT`.
- Автоматите са офиси с `isAPS = true`.
- `quote()` ползва същата заявка като `createShipment()`, в режим `calculate`, затова цената съвпада с
  тази на товарителницата.
- Етикетът е `pdfURL` от статуса на пратката.
- Директни заявки: `BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', [...])`.

## Тестов достъп

Не се иска нищо: демо потребителят и паролата са на публичната
[страница на Econt API](https://demo.econt.com/ee/services/). За реална работа се ползва профил в
e-Econt или се пише на поддръжката за интеграции (контакт на същата страница).
