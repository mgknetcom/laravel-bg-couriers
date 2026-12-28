# Changelog

All notable changes to this package are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- `Courier` contract with cities, offices, lockers, quote, create shipment, label, track and cancel.
- Capability checks (`supports(Capability::Lockers)`) and `UnsupportedOperation` for missing features.
- Readonly DTOs: `Address`, `Party`, `Parcel`, `ShipmentRequest`, `City`, `Office`, `Quote`,
  `Shipment`, `Label`, `TrackingEvent`. Money in cents (EUR); the courier answer is kept in `$raw`.
- Typed exceptions: `AuthenticationFailed`, `ValidationFailed` (with field messages),
  `CourierUnavailable`, `MissingConfiguration`. Messages hide phone numbers and email addresses.
- Manager and `BgCouriers` facade with drivers `econt`, `speedy`, `boxnow`, `sameday` and `fake`.
- Econt driver, checked against the public Econt demo.
- Speedy driver (also for DPD Bulgaria and Rapido), built from the Web API v1 documentation.
- BOX NOW driver with OAuth2 token caching, built from the partner API manual v1.69.
- Sameday driver on the Bulgarian hosts, built from the endpoints of the official SDK.
- Express One driver (offices, EXOBOX lockers, addresses from its street list), built from the public
  REST API v1 documentation. Fixtures are hand written; not yet checked against a real account.
- Evropat driver (offices and addresses, its own street list, bulk label print), built from the
  public API v2 documentation. Fixtures come from the documentation examples; not yet checked against
  a real account.
- The redactor also hides `clientKey`, `api_key`, `x-access-token` and `authorization_code`.
- Cache for offices, lockers and city lists with a configurable TTL.
- In-memory fake courier with assertions for application tests.
- `streets($cityId, $query)` with a `Street` DTO (streets and quarters) for Econt and Speedy.
- `Address` has structured `block`, `entrance`, `floor`, `apartment` and `note` fields, plus `streetId`
  and `quarterId` for couriers with a street list. Speedy gets them as separate fields, Econt as one
  "other" text.
- `requestPickup(PickupRequest)` returns a `Pickup` (Econt and Speedy). Sameday throws
  `UnsupportedOperation` with the reason: creating the AWB already books the collection.
- `labels($trackingNumbers, $size)` for many labels at once, and a `PaperSize` (A4, A6) argument on
  `label()`. Speedy prints all of them in one PDF (`Label::covers()` lists the shipments); the other
  couriers return one PDF per shipment. Merging PDFs is left to the app.
- `limits()` returns a `Limits` DTO: destinations, maximum weight, parcels and size, whether the
  shipment already books the pickup and whether the price is flat. BOX NOW: lockers only, 20 kg,
  36 x 45 x 60 cm, no price API.
- `ECONT_CD_AGREEMENT`: your Econt cash on delivery pay-out agreement, sent as `cdPayOptionsTemplate`.
- `UnsupportedOperation::for()` takes an optional reason.
- `php artisan bg-couriers:sync {driver?*}` reloads cities, offices and lockers into the cache; meant
  for the scheduler. Drivers implement `Contracts\SyncsLists`.
- Speedy loads the whole country office list once and filters it by city locally, like Econt.
- Fake courier: `withStreets()`, `withLimits()`, `requestPickup()` and `assertPickupRequested()`.
- Safe retry rule: only reads are retried. Create shipment and cancel are sent once; when they time
  out or get a 5xx, `CourierUnavailable::$outcomeUnknown` is true because the courier may have done the
  work. `withoutRetries()` gives the same behaviour to raw write calls.
- `BG_COURIERS_LIST_TIMEOUT` (default 120 seconds) for whole-country lists such as all Econt cities.
- Price breakdown in `Quote`: `delivery`, `codFee` and `insuranceFee` (each a `PriceLine` in cents)
  and `vatCents`, plus `hasBreakdown()`. Reason for the public API change: an app has to show the
  customer what the delivery, the cash on delivery fee and the insurance cost, and until now only the
  total was available without reading `$raw`. The new constructor arguments are optional and come
  after `$raw`, so existing code keeps working. A field is null when the courier does not give that
  part. `PriceLine::$vatPercent` is set when the courier gives the amount before VAT with its rate
  (Speedy), and `PriceLine::withVatCents()` then gives the amount on the same basis as the total.

- Recorded live tests (`tests/Live`, group `live`) for the public Econt demo: lists, streets and
  quarters, office and door quotes, create, label, tracking and delete, a two parcel door shipment
  with a courier request, field errors and a wrong password. They replay the recorded answers by
  default; `BG_COURIERS_RECORD=1` (or `composer test:record`) calls the demo and records again, with
  personal data removed. A manual `record` input in the GitHub workflow uploads new recordings.
- A `release` workflow, started by hand with a version: it checks the version and its
  `CHANGELOG.md` section, runs every check of normal CI, and only then tags `v<version>` and publishes
  a GitHub Release (a pre-release for `0.x`).
- A manual `live` workflow for everything that calls courier APIs; push and pull request CI never
  does. CI now also tests the lowest allowed dependencies, checks the docs and reports coverage.
- Tests for the same rules in every driver: error mapping, redaction, retries, capabilities and every
  documented tracking status; architecture tests; config publishing and the facade.

### Changed

- Data objects reject blank names, phones and city names, parcel sides that are not positive, parcel
  lists that are not `Parcel` objects and pickups with zero parcels or weight.
- An answer that is not JSON (a maintenance or proxy page) is now `CourierUnavailable` instead of
  being read as empty data. Field names in `ValidationFailed::$errors` are redacted too.
- Evropat reports an HTTP error without an error code instead of an empty answer.
- Laravel 12 support starts at 12.25, the oldest Laravel 12 release the test suite runs on with
  current PHPUnit; it is tested at the lowest and the newest allowed versions.
- The opt-in `integration` group (`BG_COURIERS_ECONT_DEMO=1`) is replaced by the `live` group above.
- Breaking (beta): `TrackingStatus::ReadyForPickup` is now `AtOffice` (`at_office`), and there is a
  new `Refused` status. `Address::$details` is replaced by the structured fields above and `note`.
  `Courier` has new methods (`limits`, `streets`, `labels`, `requestPickup`) and `label()` takes an
  optional `PaperSize`, so custom drivers should extend `AbstractDriver`.

- Documentation split into `README.md` (English) and `README.bg.md` (Bulgarian), with the details in
  `docs/en` and `docs/bg`: one page per topic and one page per courier.
- Internal cleanup with no change to the public API: token handling for BOX NOW and Sameday moved to a
  shared `CachesAccessToken` trait, and the drivers share helpers in `AbstractDriver` for HTTP status
  errors, event ordering, parcel ids, empty value filtering and office hours.
- 5xx, 401 and 403 answers now produce the same message for every courier
  ("The courier answered with HTTP 503." / "The courier refused the credentials (HTTP 401)."). Login
  failures keep their courier specific message.
