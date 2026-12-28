<?php

namespace Mgknetcom\BgCouriers\Drivers\BoxNow;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Drivers\AbstractDriver;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

/**
 * BOX NOW Partner API v1 (API integration manual v1.69). Lockers only.
 * OAuth2 client credentials; the access token is cached until it expires.
 * Prices are contractual and there is no city list, so Quote, Cities and
 * Offices are not supported.
 */
class BoxNowDriver extends AbstractDriver
{
    public function name(): string
    {
        return 'boxnow';
    }

    public function capabilities(): array
    {
        return [
            Capability::Lockers,
            Capability::CreateShipment,
            Capability::Label,
            Capability::Tracking,
            Capability::Cancel,
        ];
    }

    protected function baseUrl(): string
    {
        return $this->urlFor();
    }

    /**
     * BOX NOW has no city ids. $cityId is matched against the post code
     * (exact) or the second address line (contains), e.g. "1000" or "София".
     */
    public function lockers(?string $cityId = null): array
    {
        $all = $this->remember('destinations', function (): array {
            $data = $this->get('api/v1/destinations', ['locationType' => 'apm']);

            return array_map($this->mapLocker(...), self::rows($data['data'] ?? []));
        });

        if ($cityId === null || $cityId === '') {
            return $all;
        }

        return array_values(array_filter(
            $all,
            fn (Office $locker): bool => $locker->postCode === $cityId || self::matches($locker->cityName, $cityId),
        ));
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        if (! $request->receiver->toOffice()) {
            throw new ValidationFailed($this->name(), 'BOX NOW delivers to lockers only. Give the receiver a locker id.', ['destination.locationId' => 'required']);
        }

        $origin = $request->sender->officeId ?? self::str($this->config('origin_location_id'));

        if ($origin === null) {
            throw MissingConfiguration::key($this->name(), 'origin_location_id');
        }

        $orderNumber = $request->reference ?? 'bgc-'.Str::lower((string) Str::ulid());
        $value = $request->declaredValueCents ?? $request->codAmountCents ?? 0;
        $count = count($request->parcels);

        $payload = [
            'orderNumber' => $orderNumber,
            'invoiceValue' => Money::format($value),
            'paymentMode' => $request->hasCod() ? 'cod' : 'prepaid',
            'amountToBeCollected' => Money::format($request->hasCod() ? (int) $request->codAmountCents : 0),
            'allowReturn' => (bool) $this->config('allow_return', true),
            'origin' => $this->contact($request->sender) + ['locationId' => $origin],
            'destination' => $this->contact($request->receiver) + ['locationId' => $request->receiver->officeId],
            'items' => array_map(fn ($parcel, int $index): array => [
                'id' => $parcel->reference ?? $orderNumber.'-'.($index + 1),
                'name' => mb_substr($request->contents, 0, 100),
                'value' => Money::format(intdiv($value, $count)),
                'weight' => $parcel->weightKg,
            ], $request->parcels, array_keys($request->parcels)),
        ];

        $data = $this->post('api/v1/delivery-requests', array_replace_recursive($payload, $request->options));

        $parcelIds = array_values(array_filter(array_map(
            fn (array $parcel): ?string => self::str($parcel['id'] ?? null),
            self::rows($data['parcels'] ?? []),
        )));

        if ($parcelIds === []) {
            throw new ValidationFailed($this->name(), 'BOX NOW did not return a parcel id.');
        }

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $parcelIds[0],
            parcelIds: $parcelIds,
            raw: $data,
        );
    }

    public function label(string $trackingNumber): Label
    {
        $response = $this->authorized(fn (PendingRequest $http): Response => $http
            ->accept('application/pdf')
            ->get('api/v1/parcels/'.rawurlencode($trackingNumber).'/label.pdf'));

        $this->handle($response);

        return new Label($this->name(), $trackingNumber, $response->body());
    }

    public function track(string $trackingNumber): array
    {
        $data = $this->get('api/v1/parcels', ['parcelId' => $trackingNumber]);
        $parcel = self::rows($data['data'] ?? [])[0] ?? null;

        if ($parcel === null) {
            throw new ValidationFailed($this->name(), 'Unknown parcel.', status: 404);
        }

        $events = array_map(fn (array $event): TrackingEvent => new TrackingEvent(
            courier: $this->name(),
            status: $this->mapStatus(self::str($event['type'] ?? null)),
            description: (string) self::str($event['type'] ?? null),
            occurredAt: is_string($event['createTime'] ?? null) ? CarbonImmutable::parse($event['createTime']) : null,
            location: self::str($event['locationDisplayName'] ?? null),
            code: self::str($event['type'] ?? null),
            raw: $event,
        ), self::rows($parcel['events'] ?? []));

        usort($events, fn (TrackingEvent $a, TrackingEvent $b): int => ($a->occurredAt?->getTimestamp() ?? 0) <=> ($b->occurredAt?->getTimestamp() ?? 0));

        return $events;
    }

    public function cancel(string $trackingNumber): void
    {
        $this->post('api/v1/parcels/'.rawurlencode($trackingNumber).':cancel');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->handle($this->authorized(fn (PendingRequest $http): Response => $http->get($path, $query)));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, array $payload = []): array
    {
        return $this->handle($this->authorized(fn (PendingRequest $http): Response => $http->asJson()->post($path, $payload)));
    }

    /**
     * Sends with a bearer token. On 401 the cached token is dropped and the
     * call is tried once more with a fresh one.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    private function authorized(Closure $call): Response
    {
        $response = $this->send(fn (PendingRequest $http): Response => $call($this->withToken($http, $this->token())));

        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $this->send(fn (PendingRequest $http): Response => $call($this->withToken($http, $this->token())));
        }

        return $response;
    }

    private function withToken(PendingRequest $http, string $token): PendingRequest
    {
        $http = $http->withToken($token);
        $partner = self::str($this->config('partner_id'));

        return $partner !== null ? $http->withHeaders(['X-PartnerID' => $partner]) : $http;
    }

    private function token(): string
    {
        $key = $this->tokenKey();
        $cached = $this->cache->store($this->cacheStore())->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->send(fn (PendingRequest $http): Response => $http->asJson()->post('api/v1/auth-sessions', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->requireConfig('client_id'),
            'client_secret' => $this->requireConfig('client_secret'),
        ]));

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new AuthenticationFailed($this->name(), 'BOX NOW rejected the client id or secret.', $response->status(), self::str($response->json('code')));
        }

        $data = $this->handle($response);
        $token = self::str($data['access_token'] ?? null);

        if ($token === null) {
            throw new AuthenticationFailed($this->name(), 'BOX NOW did not return an access token.');
        }

        $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 60);
        $this->cache->store($this->cacheStore())->put($key, $token, $ttl);

        return $token;
    }

    private function forgetToken(): void
    {
        $this->cache->store($this->cacheStore())->forget($this->tokenKey());
    }

    private function tokenKey(): string
    {
        return 'bg-couriers:boxnow:token:'.sha1($this->baseUrl().'|'.$this->requireConfig('client_id'));
    }

    private function cacheStore(): ?string
    {
        $store = $this->settings['cache']['store'] ?? null;

        return is_string($store) && $store !== '' ? $store : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Response $response): array
    {
        if ($response->successful()) {
            return self::assoc($response->json());
        }

        if ($response->serverError()) {
            throw new CourierUnavailable($this->name(), 'BOX NOW answered with HTTP '.$response->status().'.', $response->status(), self::str($response->json('code')));
        }

        $code = self::str($response->json('code'));
        $message = self::str($response->json('message')) ?? 'BOX NOW rejected the request (HTTP '.$response->status().').';

        if (in_array($response->status(), [401, 403], true) && $code !== 'P414') {
            throw new AuthenticationFailed($this->name(), $message, $response->status(), $code);
        }

        throw new ValidationFailed($this->name(), $message, [$code ?? 'error' => $message], $response->status(), $code);
    }

    /**
     * @return array<string, mixed>
     */
    private function contact(Party $party): array
    {
        return array_filter([
            'contactName' => $party->name,
            'contactNumber' => Phone::international($party->phone),
            'contactEmail' => $party->email,
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapLocker(array $row): Office
    {
        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['id'] ?? null),
            type: OfficeType::Locker,
            name: (string) (self::str($row['name'] ?? null) ?? self::str($row['title'] ?? null)),
            cityName: self::str($row['addressLine2'] ?? null),
            postCode: self::str($row['postalCode'] ?? null),
            address: self::str($row['addressLine1'] ?? null),
            latitude: self::float($row['lat'] ?? null),
            longitude: self::float($row['lng'] ?? null),
            raw: $row,
        );
    }

    private function mapStatus(?string $type): TrackingStatus
    {
        return match ($type) {
            'new' => TrackingStatus::Created,
            'in-depot', 'in-transit', 'wait-for-load', 'accepted-to-locker', 'accepted-for-return' => TrackingStatus::InTransit,
            'final-destination' => TrackingStatus::ReadyForPickup,
            'delivered' => TrackingStatus::Delivered,
            'returned', 'expired-return' => TrackingStatus::Returned,
            'canceled', 'cancelled', 'cancelled-return' => TrackingStatus::Cancelled,
            default => TrackingStatus::Unknown,
        };
    }
}
