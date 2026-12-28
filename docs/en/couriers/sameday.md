# Sameday

**English** | [Български](../../bg/couriers/sameday.md)

[Documentation index](../README.md)

Driver name: `sameday`. Live host `api.sameday.bg`, demo host `sameday-api-bg.demo.zitec.com`. Token
auth, form encoded bodies.

## Capabilities

Cities, offices (PUDO partner points), lockers (easybox), quote, create shipment, label PDF (A4 or A6),
tracking, cancel.

Not supported: streets (Sameday takes the address as text) and a separate pickup request.

## Configuration

```dotenv
SAMEDAY_SANDBOX=true
SAMEDAY_USERNAME=
SAMEDAY_PASSWORD=
SAMEDAY_PICKUP_POINT_ID=
SAMEDAY_CONTACT_PERSON_ID=
SAMEDAY_SERVICE_ID=            # door delivery
SAMEDAY_LOCKER_SERVICE_ID=     # easybox
SAMEDAY_PUDO_SERVICE_ID=       # PUDO point
SAMEDAY_PAPER_SIZE=A6          # A4 or A6
```

## Notes

- Offices and lockers both come from `ooh-locations`, filtered by city name or post code.
- The service id is chosen by the receiver type: address, locker or PUDO point.
- Sameday only lets the client pay over the API, so `Payer::Receiver` is not applied.
- The price estimate (`estimate-cost`) has only the amount, the currency and the time, so the price
  breakdown of `Quote` is null.
- Creating a waybill (AWB) already books the collection from your pickup point, so `requestPickup()`
  throws `UnsupportedOperation` with that reason and `limits()->pickupWithShipment` is true.
- The token is cached until it expires and renewed once after a 401.
- The official [sameday-courier/php-sdk](https://github.com/sameday-courier/php-sdk) uses the same
  endpoints and is a fine alternative. This package uses its own thin client so every courier shares the
  same HTTP client, retries and errors.

## Test access

Ask your Sameday Bulgaria account manager for API demo credentials, plus your pickup point, contact
person and service ids.
