# BOX NOW

**English** | [Български](../../bg/couriers/boxnow.md)

[Documentation index](../README.md)

Driver name: `boxnow`. Partner API v1 with OAuth2 client credentials. Lockers only.

## Capabilities

Lockers, create shipment, label PDF, tracking, cancel.

Not supported: cities, streets, offices, quote and pickup requests. BOX NOW has no price API (prices are
in your contract), so `quote()` throws `UnsupportedOperation` and `limits()->flatPrice` is true: set a
flat price in your app.

## Limits

- Delivery to a locker only; the receiver must be `Party::atLocker()`.
- Maximum 20 kg per parcel, largest box 36 x 45 x 60 cm.

## Configuration

```dotenv
BOXNOW_SANDBOX=true
BOXNOW_CLIENT_ID=
BOXNOW_CLIENT_SECRET=
BOXNOW_ORIGIN_LOCATION_ID=     # your warehouse id from /api/v1/origins
BOXNOW_SANDBOX_URL=https://api-stage.boxnow.bg
BOXNOW_LIVE_URL=https://api-production.boxnow.bg
BOXNOW_PARTNER_ID=             # optional
```

The API host comes with your credentials. Override the two URLs if yours differ.

## Notes

- `lockers()` takes a post code or a city name as the filter; there is no city list.
- Phone numbers are sent in international format (`+359...`), as BOX NOW requires.
- Errors are `P` codes (for example `P414`) with a message.
- The access token is cached until it expires and renewed once after a 401.
- Raw calls: `BgCouriers::driver('boxnow')->get('api/v1/origins')`.

## Test access

Register the company with BOX NOW's integration support (see the
[partner API manual](https://boxnow.bg/en/diy/eshops/api)). You get a client id, client secret and the
API URL for stage.
