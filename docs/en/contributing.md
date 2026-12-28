# Contributing

**English** | [Български](../bg/contributing.md)

[Documentation index](README.md)

Issues and pull requests are welcome, especially recorded answers from real test accounts (with
personal data removed) to replace the hand written fixtures.

## Rules

- Keep each change small and covered by a Pest test with `Http::fake` fixtures.
- Run `composer lint`, `composer analyse`, `composer test` and `composer docs` before you open a pull
  request.
- Never commit credentials or real customer data. Use `.env` and the `Support\Redactor`.
- Write every driver from the courier's own API documentation.
- Use a normal hyphen in text, never the long dash.
- Update both languages of the docs (`docs/en` and `docs/bg`) and `CHANGELOG.md`.

## Adding a driver

1. Create `src/Drivers/<Name>/<Name>Driver.php` that extends `Drivers\AbstractDriver`.
2. Return its operations from `capabilities()`. Operations you do not override throw
   `UnsupportedOperation` by default.
3. Send every request through `$this->send(fn () => $this->request()->...)`, so timeouts, retries and
   connection errors behave like the other drivers. Use `throwForTransport()` for 5xx and auth answers
   and map the courier's own error format to `ValidationFailed` or `AuthenticationFailed`.
4. Cache whole lists with `$this->remember()`. For token based APIs use the `CachesAccessToken` trait.
5. Add a `create<Name>Driver()` method to `BgCouriersManager`, a config block in
   `config/bg-couriers.php`, fixtures in `tests/Fixtures/<name>` and a feature test.
6. Add a page under `docs/en/couriers` and `docs/bg/couriers`, and a column in the README tables.

## Releasing

Releases are made by the `release` workflow, never by hand:

1. Move the `## [Unreleased]` notes in `CHANGELOG.md` under a new heading such as
   `## [0.1.0] - 2027-01-10`, commit and push to `main`.
2. In GitHub open **Actions > release > Run workflow**, keep the branch `main` and enter the version
   without the `v`, for example `0.1.0`.
3. The workflow checks that the version looks like `1.2.3` (or `1.2.3-beta.1`), is greater than the
   latest tag and has its own section in `CHANGELOG.md`. Then it runs every check of normal CI (see
   [What runs where](testing.md#what-runs-where)), including the full test matrix at the lowest and the
   newest dependencies.
4. Only if every job passes does it create the tag `v0.1.0` and a GitHub Release with that
   `CHANGELOG.md` section as notes. Versions `0.x` and versions with a suffix are marked as
   pre-releases. If anything fails, there is no tag and no release; fix it and run the workflow again.

Packagist picks up new tags by itself once the package has been submitted there and the GitHub hook
is connected; there is nothing else to publish.
