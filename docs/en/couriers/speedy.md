# Speedy (DPD Bulgaria, Rapido)

**English** | [Български](../../bg/couriers/speedy.md)

[Documentation index](../README.md)

Driver name: `speedy`. REST API v1 at `api.speedy.bg/v1`. DPD Bulgaria and Rapido are part of Speedy
now, so use this driver for them too.

## Capabilities

Cities, streets, offices, lockers (APT), quote, create shipment, label PDF (many labels in one PDF),
tracking, cancel, pickup request.

## Configuration

```dotenv
SPEEDY_USERNAME=
SPEEDY_PASSWORD=
SPEEDY_CLIENT_ID=          # optional: send as this client object of your contract
SPEEDY_CLIENT_SYSTEM_ID=   # optional
SPEEDY_LANGUAGE=BG
SPEEDY_SERVICE_ID=505      # 505 = Standard 24 hours
SPEEDY_PAPER_SIZE=A6
```

Speedy has one host; test accounts are separate users on it.

## Notes

- Errors usually come with HTTP 200 and an `error` object. The JSON path of the bad field (`component`)
  becomes the key in `ValidationFailed::$errors`.
- With `SPEEDY_CLIENT_ID` the sender is your contract client; otherwise the sender name and phone are sent.
- `cities()` searches by name, or by post code when the query is digits. Speedy returns at most 10 matches.
- `streets()` searches the site's streets by name (at most 10). Block, entrance, floor, apartment,
  street id and quarter id go to Speedy as separate fields.
- `labels()` prints every shipment in one request and one PDF, in A4 or A6.
- `requestPickup()` books a visit for the listed shipments, or for all of the user's shipments when
  the list is empty.
- The whole country office list is loaded once (cached) and filtered by city locally.
- Check the services your contract allows with `call('services', [])`.
- Price breakdown from `price.details`: `net` (the base price before discounts and surcharges) is
  `delivery`, `codPremium` is `codFee` and `insurancePremium` is `insuranceFee`; `price.vat` is
  `vatCents`. Speedy gives the details before VAT, so every line has `vatPercent` (Speedy's `0.2`
  becomes `20.0`) and `withVatCents()` makes it comparable with the total. Surcharges and discounts
  (fuel, address delivery and so on) stay in `$raw`.

## Test access

Write to the API registration address at the top of the
[Speedy Web API documentation](https://api.speedy.bg/web-api.html) with your name, company and direct
phone. You get a test user on the normal host.
