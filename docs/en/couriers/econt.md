# Econt

**English** | [Български](../../bg/couriers/econt.md)

[Documentation index](../README.md)

Driver name: `econt`. JSON API at `ee.econt.com/services`, demo at `demo.econt.com/ee/services`, Basic auth.

## Capabilities

Cities, streets and quarters, offices, lockers (Econtomat), quote, create shipment, label PDF,
tracking, cancel, pickup request (needs a contact with an address).

## Configuration

```dotenv
ECONT_SANDBOX=true                 # true = demo.econt.com
ECONT_USERNAME=
ECONT_PASSWORD=
ECONT_SENDER_PAYMENT_METHOD=cash   # or "credit" with a contract
ECONT_CD_AGREEMENT=                # your cash on delivery pay-out agreement, if any
```

## Notes

- Business errors come back as HTTP 517 with nested messages. They are flattened into
  `ValidationFailed::$errors` and never retried.
- The whole country list of cities and offices is loaded once and cached; `cities()` and `offices()`
  filter it locally. The first call can take a while, so `BG_COURIERS_LIST_TIMEOUT` applies to it.
- Lockers are offices with `isAPS = true`.
- `streets()` loads all streets and quarters of a city once (cached) and filters them locally.
- Econt's address has one free text field (`other`) for block, entrance, floor, apartment and note.
- `quote()` uses the same label request as `createShipment()` in `calculate` mode, so the price matches
  the one on the waybill.
- Price breakdown: the label's `services` lines of type `C` (courier service) are `delivery`, `CD` is
  `codFee` and `OC` (declared value) is `insuranceFee`; lines of the same type are added up. Econt
  gives no VAT field, so `vatCents` and `vatPercent` are null. The amounts are as Econt sends them;
  in its answers they add up to `totalPrice`.
- The label is the `pdfURL` from the shipment status.
- Raw calls: `BgCouriers::driver('econt')->call('Nomenclatures/NomenclaturesService.getStreets.json', [...])`.

## Test access

Nothing to request: the demo user and password are printed on the public
[Econt API page](https://demo.econt.com/ee/services/). For production, use an e-Econt account or ask
Econt's integration support (contact on the same page).
