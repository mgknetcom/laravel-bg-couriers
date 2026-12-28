# Настройки

[English](../en/configuration.md) | **Български**

[Съдържание](README.md)

Публикувайте файла с настройките веднъж:

```bash
php artisan vendor:publish --tag=bg-couriers-config
```

Всичко в `config/bg-couriers.php` се чете от `.env`. Попълнете само куриерите, които ползвате.
Ключовете на всеки куриер са на неговата страница:

- [Еконт](couriers/econt.md#настройки)
- [Спиди](couriers/speedy.md#настройки)
- [BOX NOW](couriers/boxnow.md#настройки)
- [Sameday](couriers/sameday.md#настройки)

## Общи ключове

```dotenv
BG_COURIERS_DEFAULT=econt        # драйверът за app(Courier::class)

BG_COURIERS_TIMEOUT=20           # секунди за една заявка
BG_COURIERS_LIST_TIMEOUT=120     # секунди за списъците за цялата страна (градове, офиси)
BG_COURIERS_CONNECT_TIMEOUT=5
BG_COURIERS_RETRIES=2            # вижте "Повторения" по-долу
BG_COURIERS_RETRY_SLEEP=300      # милисекунди между повторенията

BG_COURIERS_CACHE=true
BG_COURIERS_CACHE_STORE=         # празно = кешът по подразбиране
BG_COURIERS_CACHE_TTL=86400      # секунди; офиси, автомати и списъци с градове
```

## Повторения

Повтарят се само мрежови грешки и отговори с HTTP 5xx, най-много `BG_COURIERS_RETRIES` пъти. Грешките
на куриера (грешни данни, грешен вход) никога не се повтарят. Тестовата или реалната среда се избира с
ключа `*_SANDBOX` на всеки куриер.

## Кеш

Офисите, автоматите и списъците с градове за цялата страна се пазят `BG_COURIERS_CACHE_TTL` секунди.
Ключовете за достъп (BOX NOW, Sameday) се пазят, докато изтекат. С `BG_COURIERS_CACHE=false` кешът за
списъците се изключва.

## Валута

Сумите са в центове. Пакетът работи в евро (`bg-couriers.currency`).
