# Testing

**English** | [Български](../bg/testing.md)

[Documentation index](README.md)

## Testing your app: the fake courier

`BgCouriers::fake()` swaps every driver for one in-memory courier. It makes no HTTP requests and
records what you sent.

```php
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Facades\BgCouriers;

$fake = BgCouriers::fake()->withQuote(650)->withOffices([...]);

// run your code that calls BgCouriers::driver('econt')->createShipment(...)

$fake->assertShipmentCreated(fn (ShipmentRequest $r, string $courier) => $courier === 'econt' && $r->codAmountCents === 2500);
$fake->assertCancelled('FAKE00000001');
$fake->assertNothingCreated();
$fake->failNextWith(new CourierUnavailable('econt', 'down'));
```

Other setters: `withCapabilities()`, `withCities()`, `withTracking()`. Tracking numbers look like
`FAKE00000001`.

## The package's own tests

```bash
composer test       # Pest, no network
composer lint       # Pint
composer analyse    # Larastan, level max
```

Every driver is tested with `Http::fake` and JSON fixtures in `tests/Fixtures/<courier>`. The Econt
fixtures were recorded from the public Econt demo (personal data replaced). The fixtures of the other
couriers are written by hand from their API documentation; each folder has a README that says so.
Recorded answers from real test accounts are welcome as pull requests.

## Opt-in live tests

The Econt tests can also run against the public Econt demo. They are skipped unless you turn them on:

```bash
BG_COURIERS_ECONT_DEMO=1 vendor/bin/pest --group=integration
```

`ECONT_DEMO_USERNAME` and `ECONT_DEMO_PASSWORD` override the public demo login. In CI the same tests
run only when the workflow is started by hand with the `econt_demo` input.
