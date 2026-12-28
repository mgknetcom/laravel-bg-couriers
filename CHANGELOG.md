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
- Cache for offices, lockers and city lists with a configurable TTL.
- In-memory fake courier with assertions for application tests.
- Safe retry rule: only reads are retried. Create shipment and cancel are sent once; when they time
  out or get a 5xx, `CourierUnavailable::$outcomeUnknown` is true because the courier may have done the
  work. `withoutRetries()` gives the same behaviour to raw write calls.
- `BG_COURIERS_LIST_TIMEOUT` (default 120 seconds) for whole-country lists such as all Econt cities.

### Changed

- Documentation split into `README.md` (English) and `README.bg.md` (Bulgarian), with the details in
  `docs/en` and `docs/bg`: one page per topic and one page per courier.
- Internal cleanup with no change to the public API: token handling for BOX NOW and Sameday moved to a
  shared `CachesAccessToken` trait, and the drivers share helpers in `AbstractDriver` for HTTP status
  errors, event ordering, parcel ids, empty value filtering and office hours.
- 5xx, 401 and 403 answers now produce the same message for every courier
  ("The courier answered with HTTP 503." / "The courier refused the credentials (HTTP 401)."). Login
  failures keep their courier specific message.
