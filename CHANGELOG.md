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
