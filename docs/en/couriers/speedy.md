# Speedy (DPD Bulgaria, Rapido)

**English** | [Български](../../bg/couriers/speedy.md)

[Documentation index](../README.md)

Driver name: `speedy`. REST API v1 at `api.speedy.bg/v1`. DPD Bulgaria and Rapido are part of Speedy
now, so use this driver for them too.

## Capabilities

Cities, offices, lockers (APT), quote, create shipment, label PDF, tracking, cancel.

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
- Check the services your contract allows with `call('services', [])`.

## Test access

Write to the API registration address at the top of the
[Speedy Web API documentation](https://api.speedy.bg/web-api.html) with your name, company and direct
phone. You get a test user on the normal host.
