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

There are two kinds of tests:

- **Driver tests** (`tests/Feature`) use `Http::fake` with JSON fixtures in `tests/Fixtures/<courier>`.
  They check what each driver sends and how it reads the answers, including errors.
- **Live tests** (`tests/Live`, Pest group `live`) run a whole flow against a courier's public demo:
  lists, quotes, creating, printing, tracking and deleting a shipment, a courier request and the error
  answers. Their answers are recorded in `tests/Fixtures/<courier>/live/`.

Only couriers with a public demo login can have live tests. Today that is Econt. The other drivers are
tested with fixtures written from their API documentation (each fixture folder has a README that says
where its answers come from). Recorded answers from real test accounts are welcome as pull requests.

## Live tests: replay and record

By default the live tests **replay** the recorded answers: no network, and they run with the rest of the
suite. Every request has to go to the same method and path, in the same order, as when it was recorded;
if the driver now sends something else, the test fails and tells you to record again.

To call the demo and **record** new answers:

```bash
BG_COURIERS_RECORD=1 vendor/bin/pest --group=live
# or
composer test:record
```

- Econt uses the public demo login from its documentation. `ECONT_DEMO_USERNAME` and
  `ECONT_DEMO_PASSWORD` override it, if Econt changes it.
- Every shipment a live test creates is deleted again in a `finally` block, also when the test fails.
- What is stored: the method, the URL without the query string, the status and the answer. Request
  bodies and headers (and with them the login) are never stored.
- What is changed before it is stored: phones, emails, personal ID numbers and IBANs anywhere; every
  text inside the sender and receiver; Bulgarian phone numbers and emails inside any text. PDF labels
  are replaced by a short stub. Whole-country lists are cut to the items the test needs.
- Look at `git diff tests/Fixtures` before you commit new recordings.

In GitHub Actions, start the `tests` workflow by hand with the `record` input. It records against the
demos and uploads the new fixtures as the `recorded-fixtures` artifact; nothing is committed for you.

### Adding a live test for another courier

1. Check that the courier publishes a demo login in its own documentation. Do not use a private test
   account in a public repository.
2. Add `tests/Live/<Courier>LiveTest.php`. In each test call
   `Recorder::start('<courier>/live/<name>', [texts to keep from long lists])` and finish in `afterEach`,
   as in `EcontLiveTest.php`.
3. Delete everything the test creates, in a `finally` block.
4. Record, read the diff, commit.
