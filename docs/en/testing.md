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

The test folders and Pest groups:

| Folder | Group | Network | What it covers |
|---|---|---|---|
| `tests/Unit` | none | never | Data objects and their validation, money, phones, the redactor. |
| `tests/Feature` | none | never | Every driver with `Http::fake` and JSON fixtures in `tests/Fixtures/<courier>`; the same error, retry, redaction, capability and tracking status rules for every driver; manager, facade, config and the sync command. |
| `tests/Arch` | `arch` | never | Code rules: strict types, final readonly data objects, no debug calls, no direct Guzzle, every driver implements the contract. |
| `tests/Live` | `live` | only with `BG_COURIERS_RECORD=1` | Whole flows against a courier's public demo, replayed from recordings by default. |

- **Driver tests** check what each driver sends and how it reads the answers, including errors.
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

## What runs where

| Workflow | When | Network |
|---|---|---|
| `tests` (runs `checks`) | every push to `main` and every pull request | never: `BG_COURIERS_RECORD` is forced to `0` |
| `release` (runs `checks` first) | started by hand, see [Releasing](contributing.md#releasing) | never |
| `live` | only started by hand from the Actions tab | yes: calls the courier demos |

`checks` runs Composer validate, Pint, Larastan, the docs check (links and no long dash), every test
except the `live` group on PHP 8.3 to 8.5 with Laravel 12 and 13 at the lowest and the newest allowed
dependencies, the `live` group as a replay, and a coverage report (uploaded as the `coverage`
artifact; the job fails below 85%).

The `live` workflow records against the demos and uploads the new fixtures as the `recorded-fixtures`
artifact; nothing is committed for you. Tests that will one day need real courier keys belong in the
`live` group too, read the keys from GitHub secrets, and skip themselves when the keys are not set.

### Adding a live test for another courier

1. Check that the courier publishes a demo login in its own documentation. Do not use a private test
   account in a public repository.
2. Add `tests/Live/<Courier>LiveTest.php`. In each test call
   `Recorder::start('<courier>/live/<name>', [texts to keep from long lists])` and finish in `afterEach`,
   as in `EcontLiveTest.php`.
3. Delete everything the test creates, in a `finally` block.
4. Record, read the diff, commit.
