<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Contracts\SyncsLists;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Limits;
use Mgknetcom\BgCouriers\Data\Pickup;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\Street;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Throwable;

abstract class AbstractDriver implements Courier, SyncsLists
{
    /** True while a non idempotent operation runs, see withoutRetries(). */
    private bool $writing = false;

    /** @var array<string, true>|null cache keys already reloaded by the running sync() */
    private ?array $refreshed = null;

    /**
     * @param  array<string, mixed>  $config  bg-couriers.couriers.{name}
     * @param  array<string, mixed>  $settings  the whole bg-couriers config
     */
    public function __construct(
        protected readonly HttpFactory $http,
        protected readonly CacheFactory $cache,
        protected readonly array $config,
        protected readonly array $settings = [],
    ) {}

    abstract public function name(): string;

    abstract protected function baseUrl(): string;

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function limits(): Limits
    {
        return new Limits;
    }

    public function cities(string $query, int $limit = 20): array
    {
        throw UnsupportedOperation::for($this->name(), Capability::Cities);
    }

    public function streets(string $cityId, string $query = '', int $limit = 20): array
    {
        throw UnsupportedOperation::for($this->name(), Capability::Streets);
    }

    public function offices(?string $cityId = null): array
    {
        throw UnsupportedOperation::for($this->name(), Capability::Offices);
    }

    public function lockers(?string $cityId = null): array
    {
        throw UnsupportedOperation::for($this->name(), Capability::Lockers);
    }

    public function quote(ShipmentRequest $request): Quote
    {
        throw UnsupportedOperation::for($this->name(), Capability::Quote);
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        throw UnsupportedOperation::for($this->name(), Capability::CreateShipment);
    }

    public function label(string $trackingNumber, ?PaperSize $size = null): Label
    {
        throw UnsupportedOperation::for($this->name(), Capability::Label);
    }

    /** One label per shipment. Drivers with a bulk print endpoint override this. */
    public function labels(array $trackingNumbers, ?PaperSize $size = null): array
    {
        return array_map(fn (string $number): Label => $this->label($number, $size), $trackingNumbers);
    }

    public function track(string $trackingNumber): array
    {
        throw UnsupportedOperation::for($this->name(), Capability::Tracking);
    }

    public function cancel(string $trackingNumber): void
    {
        throw UnsupportedOperation::for($this->name(), Capability::Cancel);
    }

    public function requestPickup(PickupRequest $request): Pickup
    {
        throw UnsupportedOperation::for($this->name(), Capability::Pickup);
    }

    public function sync(): array
    {
        $this->refreshed = [];

        try {
            return array_map(fn (Closure $load): int => count($load()), $this->syncedLists());
        } finally {
            $this->refreshed = null;
        }
    }

    /**
     * Lists that sync() reloads. Drivers add their own, such as a whole-country city list.
     *
     * @return array<string, Closure(): array<mixed>>
     */
    protected function syncedLists(): array
    {
        $lists = [];

        if ($this->supports(Capability::Offices)) {
            $lists['offices'] = fn (): array => $this->offices();
        }

        if ($this->supports(Capability::Lockers)) {
            $lists['lockers'] = fn (): array => $this->lockers();
        }

        return $lists;
    }

    /** The paper size asked for, or the driver's configured default. */
    protected function paperSize(?PaperSize $size, PaperSize $default = PaperSize::A6): PaperSize
    {
        return $size ?? PaperSize::tryFrom(strtoupper((string) self::str($this->config('paper_size')))) ?? $default;
    }

    /**
     * Local "contains" filter and limit for street lists.
     *
     * @param  list<Street>  $streets
     * @return list<Street>
     */
    protected static function filterStreets(array $streets, string $query, int $limit): array
    {
        $query = trim($query);

        if ($query !== '') {
            $streets = array_values(array_filter($streets, fn (Street $street): bool => self::matches($street->name, $query) || self::matches($street->nameEn, $query)));
        }

        return array_slice($streets, 0, max(1, $limit));
    }

    /**
     * Runs an operation that changes data at the courier (create, cancel, pickup) without retries.
     *
     * Safe retry rule: only reads are retried. A write that timed out or got a 5xx may still have
     * been done by the courier, so sending it again could create a second waybill. Such failures
     * throw CourierUnavailable with $outcomeUnknown = true, and the app decides what to do.
     * Wrap raw write calls (call(), post()) in this method as well.
     *
     * @template T
     *
     * @param  Closure(static): T  $operation
     * @return T
     */
    public function withoutRetries(Closure $operation): mixed
    {
        $previous = $this->writing;
        $this->writing = true;

        try {
            return $operation($this);
        } finally {
            $this->writing = $previous;
        }
    }

    protected function request(): PendingRequest
    {
        $http = (array) ($this->settings['http'] ?? []);

        return $this->http->baseUrl($this->baseUrl())
            ->timeout(self::int($http['timeout'] ?? null, 20))
            ->connectTimeout(self::int($http['connect_timeout'] ?? null, 5))
            ->retry(
                $this->writing ? 1 : max(1, 1 + self::int($http['retries'] ?? null, 2)),
                self::int($http['retry_sleep'] ?? null, 300),
                fn (Throwable $e): bool => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $this->shouldRetry($e->response)),
                throw: false,
            )
            ->acceptJson();
    }

    /** Only temporary failures are retried. Drivers narrow this down further. */
    protected function shouldRetry(Response $response): bool
    {
        return $response->serverError();
    }

    /**
     * Runs the call and turns network failures into CourierUnavailable.
     * The original exception is not chained, its message can hold the URL.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    protected function send(Closure $call, ?int $timeout = null): Response
    {
        try {
            $request = $this->request();

            return $call($timeout !== null ? $request->timeout($timeout) : $request);
        } catch (ConnectionException) {
            throw new CourierUnavailable(
                $this->name(),
                $this->writing
                    ? 'No answer from the courier API. The operation may have been done; check before sending it again.'
                    : 'Could not connect to the courier API.',
                outcomeUnknown: $this->writing,
            );
        }
    }

    /**
     * Caches slow lists. Values must be serialisable (our DTOs are).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function remember(string $key, Closure $callback): mixed
    {
        $cache = (array) ($this->settings['cache'] ?? []);

        if (! ($cache['enabled'] ?? true)) {
            return $callback();
        }

        $store = $this->cache->store($this->cacheStore());
        $prefix = is_string($cache['prefix'] ?? null) ? $cache['prefix'] : 'bg-couriers';
        $key = $prefix.':'.$this->name().':'.$key;
        $ttl = self::int($cache['ttl'] ?? null, 86400);

        // During sync() every list is loaded fresh once, even when it is still cached.
        if ($this->refreshed !== null && ! isset($this->refreshed[$key])) {
            $this->refreshed[$key] = true;
            $value = $callback();
            $store->put($key, $value, $ttl);

            return $value;
        }

        return $store->remember($key, $ttl, $callback);
    }

    protected function config(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    protected function requireConfig(string $key): string
    {
        $value = $this->config($key);

        if (! is_scalar($value) || (string) $value === '') {
            throw MissingConfiguration::key($this->name(), $key);
        }

        return (string) $value;
    }

    protected function sandbox(): bool
    {
        return (bool) $this->config('sandbox', true);
    }

    protected function urlFor(string $key = 'base_url'): string
    {
        $url = $this->config($key);

        if (is_array($url)) {
            $url = $url[$this->sandbox() ? 'sandbox' : 'live'] ?? null;
        }

        if (! is_string($url) || $url === '') {
            throw MissingConfiguration::key($this->name(), $key);
        }

        return rtrim($url, '/');
    }

    protected function currency(): string
    {
        $currency = $this->settings['currency'] ?? 'EUR';

        return is_string($currency) ? $currency : 'EUR';
    }

    /**
     * @return array<string, mixed>
     */
    protected static function assoc(mixed $array): array
    {
        if (! is_array($array)) {
            return [];
        }

        /** @var array<string, mixed> $array */
        return $array;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function rows(mixed $array): array
    {
        if (! is_array($array)) {
            return [];
        }

        return array_values(array_map(self::assoc(...), array_filter($array, 'is_array')));
    }

    protected static function str(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }

        return is_scalar($value) ? trim((string) $value) : null;
    }

    /** Timeout for large, slow list calls such as all cities or all offices. */
    protected function listTimeout(): int
    {
        $http = (array) ($this->settings['http'] ?? []);

        return self::int($http['list_timeout'] ?? null, 120);
    }

    protected static function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    protected function cacheStore(): ?string
    {
        $cache = (array) ($this->settings['cache'] ?? []);

        return isset($cache['store']) && is_string($cache['store']) && $cache['store'] !== '' ? $cache['store'] : null;
    }

    protected static function float(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * The JSON of an answer. An empty body is null; a body that is not JSON (a maintenance or proxy
     * page) is an error, so it is never read as "no data".
     */
    protected function decode(Response $response): mixed
    {
        $body = trim($response->body());

        if ($body === '') {
            return null;
        }

        $data = json_decode($body, true);

        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            throw new CourierUnavailable(
                $this->name(),
                'The courier answered with something that is not JSON (HTTP '.$response->status().').',
                $response->status(),
                outcomeUnknown: $this->writing,
            );
        }

        return $data;
    }

    /**
     * Throws for answers that are not about the data: 5xx and, when asked, 401 and 403.
     */
    protected function throwForTransport(Response $response, bool $authStatuses = true): void
    {
        if ($response->serverError()) {
            throw new CourierUnavailable(
                $this->name(),
                'The courier answered with HTTP '.$response->status().'.',
                $response->status(),
                outcomeUnknown: $this->writing,
            );
        }

        if ($authStatuses && in_array($response->status(), [401, 403], true)) {
            throw new AuthenticationFailed($this->name(), 'The courier refused the credentials (HTTP '.$response->status().').', $response->status());
        }
    }

    /**
     * @param  list<TrackingEvent>  $events
     * @return list<TrackingEvent>
     */
    protected static function oldestFirst(array $events): array
    {
        usort($events, fn (TrackingEvent $a, TrackingEvent $b): int => ($a->occurredAt?->getTimestamp() ?? 0) <=> ($b->occurredAt?->getTimestamp() ?? 0));

        return $events;
    }

    /**
     * Picks one non empty string field from every row, e.g. parcel ids.
     *
     * @return list<string>
     */
    protected static function pluck(mixed $rows, string $key): array
    {
        return array_values(array_filter(array_map(
            fn (array $row): ?string => self::str($row[$key] ?? null),
            self::rows($rows),
        )));
    }

    /**
     * Drops null and empty string values, keeps false and 0.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected static function filled(array $values): array
    {
        return array_filter($values, fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * Office hours in the common "mon" to "sun" shape.
     *
     * @return array<string, string>
     */
    protected static function weekHours(?string $weekdays, ?string $saturday = null, ?string $sunday = null): array
    {
        $hours = $weekdays !== null ? array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], $weekdays) : [];

        if ($saturday !== null) {
            $hours['sat'] = $saturday;
        }

        if ($sunday !== null) {
            $hours['sun'] = $sunday;
        }

        return $hours;
    }

    /**
     * Local city search over a whole-country list: post code or part of the name, exact and prefix
     * matches first, the way people expect a search box to work.
     *
     * @param  list<City>  $cities
     * @return list<City>
     */
    protected static function searchCities(array $cities, string $query, int $limit): array
    {
        $query = trim($query);
        $rank = fn (string $name): int => mb_strtolower($name) === mb_strtolower($query) ? 0 : (mb_stripos($name, $query) === 0 ? 1 : 2);

        $found = array_values(array_filter(
            $cities,
            fn (City $city): bool => $city->postCode === $query || self::matches($city->name, $query) || self::matches($city->nameEn, $query),
        ));

        usort($found, fn (City $a, City $b): int => [$rank($a->name), $a->name] <=> [$rank($b->name), $b->name]);

        return array_slice($found, 0, max(1, $limit));
    }

    /**
     * Normalises a courier status text (Bulgarian or English) for couriers without status codes.
     * The order matters: "out for delivery" is checked before "delivered".
     */
    protected static function statusFromText(?string $text): TrackingStatus
    {
        $text = mb_strtolower(trim((string) $text));

        return match (true) {
            $text === '' => TrackingStatus::Unknown,
            (bool) preg_match('/анулир|отмен|cancel/u', $text) => TrackingStatus::Cancelled,
            (bool) preg_match('/отказ|refus/u', $text) => TrackingStatus::Refused,
            (bool) preg_match('/върн|return/u', $text) => TrackingStatus::Returned,
            (bool) preg_match('/неуспеш|недостав|failed|unsuccessful/u', $text) => TrackingStatus::FailedAttempt,
            (bool) preg_match('/в доставка|за доставка|раздаване|out for delivery/u', $text) => TrackingStatus::OutForDelivery,
            (bool) preg_match('/доставен|доставена|получен|delivered/u', $text) => TrackingStatus::Delivered,
            (bool) preg_match('/в офис|в автомат|чака получ|за получаване|at office|ready for pick/u', $text) => TrackingStatus::AtOffice,
            (bool) preg_match('/създаден|създадена|създаване|регистрир|created/u', $text) => TrackingStatus::Created,
            default => TrackingStatus::InTransit,
        };
    }

    /** Case and accent insensitive "contains" used for local filtering. */
    protected static function matches(?string $haystack, string $needle): bool
    {
        return $haystack !== null && $needle !== '' && mb_stripos($haystack, $needle) !== false;
    }
}
