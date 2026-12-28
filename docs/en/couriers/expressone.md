# Express One

**English** | [Български](../../bg/couriers/expressone.md)

[Documentation index](../README.md)

Driver name: `expressone`. REST API v1 at `system.expressone.bg/api/web/1`
([documentation](https://system.expressone.bg/api/web/site/documentation)). Login in two steps
(authorize, access token); the token is cached until it expires.

## Capabilities

Cities, streets and quarters, offices, lockers (EXOBOX), quote, create shipment, label PDF, tracking,
cancel, pickup request.

## Configuration

```dotenv
EXPRESSONE_USERNAME=
EXPRESSONE_PASSWORD=
EXPRESSONE_SENDER_OBJECT_ID=   # optional: your sending address id from list-object
EXPRESSONE_PAPER_SIZE=         # A4, A6 or empty for your account's label setting
```

The REST account is not the same as your my.expressone.bg login. There is one host and no public
sandbox.

## Limits and notes

- Express One blocks your IP for 30 minutes after more than 60 requests a minute. The city, office and
  street lists are cached; refresh them with `bg-couriers:sync`, not on every page view.
- Addresses should use the Express One street list: pass `streetId` (or `quarterId`) from `streets()`.
  Without one, the whole address goes into the free text field, as the API requires.
- `quote()` prices by destination city, total weight, cash on delivery and insurance only. For an
  office or locker receiver the city is taken from the office list.
- Price breakdown from the `calculate-bol` answer: `TAX_SERVICE` is `delivery`, `TAX_INSURANCE` is
  `insuranceFee` and `TAX_VAT` is `vatCents`. That answer has no cash on delivery fee, so `codFee` is
  null. The documentation does not give a VAT rate per amount, so `vatPercent` is null.
- The sender is the default address of your account, or `EXPRESSONE_SENDER_OBJECT_ID`.
- Labels come back as base64 and are decoded to PDF bytes. A4 asks for the "PDF" format and A6 for
  the "label" format.
- `requestPickup()` has no date at Express One; the time window is sent as "13:00-17:00".
- Errors come with HTTP 200, a message and no data; they become `ValidationFailed`, or
  `AuthenticationFailed` for login and token problems.
- Tracking statuses are names, not codes, so they are normalised from the text.
- Raw calls: `BgCouriers::driver('expressone')->post('list-country')`.

## Test access

Express One gives REST API accounts to business clients. Ask your Express One sales contact for a REST
API user.
