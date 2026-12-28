# Contributing

**English** | [Български](../bg/contributing.md)

[Documentation index](README.md)

Issues and pull requests are welcome, especially recorded answers from real test accounts (with
personal data removed) to replace the hand written fixtures.

## Rules

- Keep each change small and covered by a Pest test with `Http::fake` fixtures.
- Run `composer lint`, `composer analyse` and `composer test` before you open a pull request.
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
