# BOX NOW

[English](../../en/couriers/boxnow.md) | **Български**

[Съдържание](../README.md)

Име на драйвера: `boxnow`. Partner API v1 с OAuth2 (client credentials). Само автомати.

## Възможности

Автомати, създаване на пратка, етикет PDF, проследяване, анулиране.

Не се поддържат: населени места, улици, офиси, цена и заявка за куриер. BOX NOW няма API за цена (цените
са по договор), затова `quote()` хвърля `UnsupportedOperation`, а `limits()->flatPrice` е true: задайте
фиксирана цена в приложението.

## Ограничения

- Доставка само до автомат; получателят трябва да е `Party::atLocker()`.
- Най-много 20 кг на пратка, най-голямата клетка е 36 x 45 x 60 см.

## Настройки

```dotenv
BOXNOW_SANDBOX=true
BOXNOW_CLIENT_ID=
BOXNOW_CLIENT_SECRET=
BOXNOW_ORIGIN_LOCATION_ID=     # кодът на склада ви от /api/v1/origins
BOXNOW_SANDBOX_URL=https://api-stage.boxnow.bg
BOXNOW_LIVE_URL=https://api-production.boxnow.bg
BOXNOW_PARTNER_ID=             # по желание
```

Адресът на API идва заедно с данните за достъп. Сменете двата адреса, ако вашите са различни.

## Бележки

- `lockers()` филтрира по пощенски код или име на град; няма списък с населени места.
- Телефоните се изпращат в международен формат (`+359...`), както изисква BOX NOW.
- Грешките са кодове `P` (например `P414`) със съобщение.
- Ключът за достъп се пази, докато изтече, и се подновява веднъж след отговор 401.
- Директни заявки: `BgCouriers::driver('boxnow')->get('api/v1/origins')`.

## Тестов достъп

Фирмата се регистрира при поддръжката за интеграции на BOX NOW (вижте
[ръководството за партньорския API](https://boxnow.bg/en/diy/eshops/api)). Получавате client id, client
secret и адрес на тестовия API.
