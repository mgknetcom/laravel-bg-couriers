# Evropat

**English** | [Български](../../bg/couriers/evropat.md)

[Documentation index](../README.md)

Driver name: `evropat`. Evropat 2000 API v2 at `api.evropat.com` ([documentation](https://api.evropat.com)).
Every call is a POST with your API key in the body.

## Capabilities

Cities (destinations), streets and quarters, offices, quote, create shipment, label PDF (up to 200
waybills in one PDF, A4 or A6), tracking, cancel, pickup request.

Not supported: lockers. Evropat's boxes are only in other countries; in Bulgaria it delivers to its
offices and to addresses.

## Limits

- Offices and addresses only.
- Up to 10 parcels and 0.5 to 2000 kg per shipment (lighter shipments are sent as 0.5 kg).

## Configuration

```dotenv
EVROPAT_API_KEY=
EVROPAT_CLIENT_NUMBER=          # your contract number: contract prices and payment by invoice
EVROPAT_SENDER_FILE_ID=         # optional: a sender from your client library (getclientaddresses)
EVROPAT_SENDER_DESTINATION_ID=  # optional: sender city when the sender has no office or city id
EVROPAT_PAPER_SIZE=A4           # A4 or A6
```

## Notes

- Evropat works with its own city ids ("destinations"). Take them from `cities()`; for an office
  sender or receiver the city is looked up in the cached office list.
- Use `streets()` and pass the id as `streetId` (or `quarterId`): Evropat's waybill wants an address
  from its list. Block, entrance, floor, apartment and note are sent as separate fields.
- Without `EVROPAT_CLIENT_NUMBER` the delivery is paid in cash by the sender or the receiver; with it,
  on the contract's invoice.
- Prices come in the main currency and a second currency; the driver returns the EUR one.
- Price breakdown: `mainServicePrice` is `delivery`, `cashOnDeliveryPrice` is `codFee` and
  `insurancePrice` is `insuranceFee`. Evropat gives these only in its main currency, so they are
  filled only when the main currency is EUR. The answer has no VAT field, so `vatCents` is null.
- Errors come with HTTP 200 and a code such as `INVALID_RECIPIENT_PHONE`, which becomes the field
  `recipientPhone` in `ValidationFailed::$errors`. `INVALID_CLIENT_KEY` is an `AuthenticationFailed`.
- Only waybills in status "Created" or "Printed" can be cancelled.
- A courier request uses the first waybill as its template; Evropat adds later waybills with the same
  sender data to it.
- Raw calls: `BgCouriers::driver('evropat')->call('getcountries')`.

## Test access

Create an account in the Evropat web module (`online.evropat.com`), then ask Evropat sales to enable
the API settings; the key is generated there. There is no public sandbox.
