# Configuration

**English** | [Български](../bg/configuration.md)

[Documentation index](README.md)

Publish the config file once:

```bash
php artisan vendor:publish --tag=bg-couriers-config
```

Everything in `config/bg-couriers.php` reads from `.env`. Only fill in the couriers you use. The keys
of each courier are listed on its own page:

- [Econt](couriers/econt.md#configuration)
- [Speedy](couriers/speedy.md#configuration)
- [BOX NOW](couriers/boxnow.md#configuration)
- [Sameday](couriers/sameday.md#configuration)
- [Express One](couriers/expressone.md#configuration)
- [Evropat](couriers/evropat.md#configuration)

## Shared keys

```dotenv
BG_COURIERS_DEFAULT=econt        # the driver used by app(Courier::class)

BG_COURIERS_TIMEOUT=20           # seconds for one request
BG_COURIERS_LIST_TIMEOUT=120     # seconds for whole-country lists (cities, offices)
BG_COURIERS_CONNECT_TIMEOUT=5
BG_COURIERS_RETRIES=2            # see "Retries" below
BG_COURIERS_RETRY_SLEEP=300      # milliseconds between retries

BG_COURIERS_CACHE=true
BG_COURIERS_CACHE_STORE=         # empty = the default cache store
BG_COURIERS_CACHE_TTL=86400      # seconds; offices, lockers and city lists
```

## Retries

Only reads (cities, offices, quotes, labels, tracking) are retried, only after a network error or an
HTTP 5xx answer, and only up to `BG_COURIERS_RETRIES` times. Courier business errors (bad data, wrong
login) are never retried.

Writes (create shipment, cancel, pickup request) are sent once. If a write times out or gets a 5xx, the
courier may still have done it, and a second try could create a second waybill. Such a failure throws
`CourierUnavailable` with `$outcomeUnknown = true`; check at the courier (or track by your reference)
before you send it again. Wrap your own raw write calls the same way:

```php
$speedy->withoutRetries(fn ($speedy) => $speedy->call('pickup', [...]));
```
 Sandbox and live hosts are chosen
with the `*_SANDBOX` key of each courier.

## Cache

Offices, lockers and whole-country city lists are cached for `BG_COURIERS_CACHE_TTL` seconds. Access
tokens (BOX NOW, Sameday) are cached until they expire. Set `BG_COURIERS_CACHE=false` to turn the list
cache off.

## Currency

Amounts are in cents. The package works in EUR (`bg-couriers.currency`).
