<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers\Sameday;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Limits;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Parcel;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\Pickup;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Drivers\AbstractDriver;
use Mgknetcom\BgCouriers\Drivers\Concerns\CachesAccessToken;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\UnsupportedOperation;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;
use Throwable;

/**
 * Sameday API (same endpoints as the official sameday-courier/php-sdk),
 * Bulgarian hosts api.sameday.bg and sameday-api-bg.demo.zitec.com.
 *
 * Token auth: POST /api/authenticate with X-AUTH-USERNAME and X-AUTH-PASSWORD,
 * then X-AUTH-TOKEN on every call. Request bodies are form encoded.
 * Offices are PUDO points and lockers are easybox, both from /api/client/ooh-locations.
 */
class SamedayDriver extends AbstractDriver
{
    use CachesAccessToken;

    private const OOH_LOCKER = 0;

    private const MAX_PAGES = 50;

    public function name(): string
    {
        return 'sameday';
    }

    public function capabilities(): array
    {
        return [
            Capability::Cities,
            Capability::Offices,
            Capability::Lockers,
            Capability::Quote,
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

    public function cities(string $query, int $limit = 20): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $filter = ctype_digit($query) ? ['postalCode' => $query] : ['name' => $query];
        $data = $this->get('api/geolocation/city', $filter + ['page' => 1, 'countPerPage' => max(1, $limit)]);

        return array_map(function (array $row): City {
            $county = self::assoc($row['county'] ?? []);

            return new City(
                courier: $this->name(),
                id: (string) self::str($row['id'] ?? null),
                name: (string) self::str($row['name'] ?? null),
                postCode: self::str($row['postalCode'] ?? null),
                region: self::str($county['name'] ?? null),
                raw: $row,
            );
        }, self::rows($data['data'] ?? []));
    }

    /**
     * PUDO partner points. $cityId is matched against the city name or post
     * code, because ooh-locations return city names and not ids.
     */
    public function offices(?string $cityId = null): array
    {
        return $this->locations(OfficeType::Office, $cityId);
    }

    /**
     * easybox lockers. $cityId works like in offices().
     */
    public function lockers(?string $cityId = null): array
    {
        return $this->locations(OfficeType::Locker, $cityId);
    }

    public function quote(ShipmentRequest $request): Quote
    {
        $body = $this->awb($request);
        unset($body['clientInternalReference'], $body['observation'], $body['lockerLastMile'], $body['oohLastMile']);

        $data = $this->post('api/awb/estimate-cost', $body);

        return new Quote(
            courier: $this->name(),
            priceCents: Money::toCents(self::float($data['amount'] ?? null)),
            currency: self::str($data['currency'] ?? null) ?? $this->currency(),
            serviceCode: self::str($body['service']),
            raw: $data,
        );
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $body = $this->awb($request);
        $data = $this->withoutRetries(fn (): array => $this->post('api/awb', $body));
        $number = self::str($data['awbNumber'] ?? null);

        if ($number === null) {
            throw new ValidationFailed($this->name(), 'Sameday did not return an AWB number.');
        }

        $parcelIds = self::pluck($data['parcels'] ?? [], 'awbNumber');

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $number,
            parcelIds: $parcelIds === [] ? [$number] : $parcelIds,
            price: isset($data['awbCost']) ? new Quote(
                courier: $this->name(),
                priceCents: Money::toCents(self::float($data['awbCost'])),
                currency: $request->currency,
                serviceCode: self::str($body['service']),
                raw: $data,
            ) : null,
            labelUrl: self::str($data['pdfLink'] ?? null),
            raw: $data,
        );
    }

    public function limits(): Limits
    {
        return new Limits(pickupWithShipment: true);
    }

    /**
     * Sameday has no separate courier request: creating the AWB books the collection from your
     * pickup point (SAMEDAY_PICKUP_POINT_ID).
     */
    public function requestPickup(PickupRequest $request): Pickup
    {
        throw UnsupportedOperation::for($this->name(), Capability::Pickup, 'Creating the AWB already books the collection from your pickup point.');
    }

    public function label(string $trackingNumber, ?PaperSize $size = null): Label
    {
        $size = $this->paperSize($size)->value;
        $response = $this->authorized(fn (PendingRequest $http): Response => $http
            ->accept('application/pdf')
            ->get('api/awb/download/'.rawurlencode($trackingNumber).'/'.$size));

        if (! $response->successful()) {
            $this->handle($response);
        }

        return new Label($this->name(), $trackingNumber, $response->body());
    }

    public function track(string $trackingNumber): array
    {
        $data = $this->get('api/client/awb/'.rawurlencode($trackingNumber).'/status');

        $events = array_map(fn (array $row): TrackingEvent => new TrackingEvent(
            courier: $this->name(),
            status: $this->mapStatus($row),
            description: (string) (self::str($row['statusLabel'] ?? null) ?? self::str($row['status'] ?? null) ?? ''),
            occurredAt: $this->date($row['statusDate'] ?? null),
            location: self::str($row['transitLocation'] ?? null) ?? self::str($row['county'] ?? null),
            code: self::str($row['statusId'] ?? null),
            raw: $row,
        ), self::rows($data['expeditionHistory'] ?? []));

        return self::oldestFirst($events);
    }

    public function cancel(string $trackingNumber): void
    {
        $this->withoutRetries(fn (): array => $this->handle($this->authorized(fn (PendingRequest $http): Response => $http->delete('api/awb/'.rawurlencode($trackingNumber)))));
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
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->handle($this->authorized(fn (PendingRequest $http): Response => $http->asForm()->post($path, $body)));
    }

    /**
     * @return array<string, mixed>
     */
    private function awb(ShipmentRequest $request): array
    {
        $receiver = $request->receiver;
        $cod = $request->hasCod() ? Money::fromCents((int) $request->codAmountCents) : 0;

        $body = [
            'pickupPoint' => $this->requireConfig('pickup_point_id'),
            'contactPerson' => $this->requireConfig('contact_person_id'),
            'packageType' => 0,
            'packageNumber' => count($request->parcels),
            'packageWeight' => $request->totalWeightKg(),
            'service' => $request->serviceCode ?? $this->serviceFor($receiver),
            // 1 = the client (you) pays. Sameday does not offer recipient payment over the API.
            'awbPayment' => 1,
            'cashOnDelivery' => $cod,
            'insuredValue' => $request->hasDeclaredValue() ? Money::fromCents((int) $request->declaredValueCents) : 0,
            'thirdPartyPickup' => 0,
            'awbRecipient' => $this->recipient($receiver),
            'parcels' => array_map(fn (Parcel $parcel): array => self::filled([
                'weight' => $parcel->weightKg,
                'width' => $parcel->widthCm,
                'length' => $parcel->lengthCm,
                'height' => $parcel->heightCm,
            ]), $request->parcels),
            'observation' => mb_substr($request->contents, 0, 100),
            'currency' => $request->currency,
        ];

        if ($request->reference !== null) {
            $body['clientInternalReference'] = $request->reference;
        }

        if ($receiver->toOffice()) {
            $body[$receiver->officeType === OfficeType::Locker ? 'lockerLastMile' : 'oohLastMile'] = $receiver->officeId;
        }

        /** @var array<string, mixed> */
        return array_replace_recursive($body, $request->options);
    }

    private function serviceFor(Party $receiver): string
    {
        if ($receiver->toOffice()) {
            return $this->requireConfig($receiver->officeType === OfficeType::Locker ? 'locker_service_id' : 'pudo_service_id');
        }

        return $this->requireConfig('service_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function recipient(Party $party): array
    {
        $recipient = [
            'name' => $party->name,
            'phoneNumber' => Phone::clean($party->phone),
            'personType' => $party->companyName === null ? 0 : 1,
        ];

        if ($party->companyName !== null) {
            $recipient['companyName'] = $party->companyName;
        }

        if ($party->email !== null) {
            $recipient['email'] = $party->email;
        }

        $address = $party->address;

        if ($address !== null) {
            if ($address->cityId !== null && ctype_digit($address->cityId)) {
                $recipient['city'] = (int) $address->cityId;
            } else {
                $recipient['cityString'] = $address->cityName;
            }

            if ($address->region !== null) {
                $recipient[ctype_digit($address->region) ? 'county' : 'countyString'] = ctype_digit($address->region) ? (int) $address->region : $address->region;
            }

            $recipient['address'] = $address->line();

            if ($address->postCode !== null) {
                $recipient['postalCode'] = $address->postCode;
            }
        }

        return $recipient;
    }

    /**
     * @return list<Office>
     */
    private function locations(OfficeType $type, ?string $cityId): array
    {
        $all = $this->remember('ooh-locations', function (): array {
            $locations = [];
            $page = 1;

            do {
                $data = $this->get('api/client/ooh-locations', ['page' => $page, 'countPerPage' => 500]);
                array_push($locations, ...array_map($this->mapLocation(...), self::rows($data['data'] ?? [])));
                $pages = self::int($data['pages'] ?? null, 1);
                $page++;
            } while ($page <= $pages && $page <= self::MAX_PAGES);

            return $locations;
        });

        return array_values(array_filter(
            $all,
            fn (Office $office): bool => $office->type === $type
                && ($cityId === null || $office->postCode === $cityId || mb_strtolower((string) $office->cityName) === mb_strtolower($cityId)),
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapLocation(array $row): Office
    {
        $days = [1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun'];
        $hours = [];

        foreach (self::rows($row['schedule'] ?? []) as $entry) {
            $day = $days[self::int($entry['day'] ?? null)] ?? null;
            $open = self::str($entry['openingHour'] ?? null);
            $close = self::str($entry['closingHour'] ?? null);

            if ($day !== null && $open !== null && $close !== null) {
                $hours[$day] = substr($open, 0, 5).'-'.substr($close, 0, 5);
            }
        }

        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['oohId'] ?? $row['lockerId'] ?? null),
            type: self::int($row['oohType'] ?? null, self::OOH_LOCKER) === self::OOH_LOCKER ? OfficeType::Locker : OfficeType::Office,
            name: (string) self::str($row['name'] ?? null),
            cityName: self::str($row['city'] ?? null),
            postCode: self::str($row['postalCode'] ?? null),
            address: self::str($row['address'] ?? null),
            latitude: self::float($row['lat'] ?? null),
            longitude: self::float($row['lng'] ?? null),
            workingHours: $hours,
            raw: $row,
        );
    }

    /**
     * Sameday has many status ids and no public list, so this maps by the
     * words in the status. The original id stays in TrackingEvent::$code.
     *
     * @param  array<string, mixed>  $row
     */
    private function mapStatus(array $row): TrackingStatus
    {
        $text = mb_strtolower(implode(' ', array_filter([
            self::str($row['status'] ?? null),
            self::str($row['statusLabel'] ?? null),
            self::str($row['statusState'] ?? null),
        ])));

        return match (true) {
            $text === '' => TrackingStatus::Unknown,
            (bool) preg_match('/анулир|cancel|anulat/u', $text) => TrackingStatus::Cancelled,
            (bool) preg_match('/върн|return|retur/u', $text) => TrackingStatus::Returned,
            (bool) preg_match('/отказ|refuz|refused/u', $text) => TrackingStatus::Refused,
            (bool) preg_match('/неуспеш|failed|nereusit/u', $text) => TrackingStatus::FailedAttempt,
            (bool) preg_match('/доставен|delivered|livrat/u', $text) => TrackingStatus::Delivered,
            (bool) preg_match('/easybox|locker|pudo|за получаване|ready for pick/u', $text) => TrackingStatus::AtOffice,
            (bool) preg_match('/в доставка|out for delivery|în livrare|in livrare/u', $text) => TrackingStatus::OutForDelivery,
            (bool) preg_match('/създаден|awb created|creat/u', $text) => TrackingStatus::Created,
            default => TrackingStatus::InTransit,
        };
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    protected function fetchToken(): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->withHeaders([
                'X-AUTH-USERNAME' => $this->requireConfig('username'),
                'X-AUTH-PASSWORD' => $this->requireConfig('password'),
            ])
            ->asForm()
            ->post('api/authenticate', ['remember_me' => 1]));

        if (in_array($response->status(), [400, 401, 403], true)) {
            throw new AuthenticationFailed($this->name(), 'Sameday rejected the username or password.', $response->status());
        }

        $data = $this->handle($response);
        $token = self::str($data['token'] ?? null) ?? throw new AuthenticationFailed($this->name(), 'Sameday did not return a token.');
        $expires = $this->date($data['expire_at'] ?? null);

        return [$token, $expires !== null ? (int) CarbonImmutable::now()->diffInSeconds($expires, false) - 300 : 3600];
    }

    protected function withAccessToken(PendingRequest $http, string $token): PendingRequest
    {
        return $http->withHeaders(['X-AUTH-TOKEN' => $token]);
    }

    protected function tokenOwner(): string
    {
        return $this->requireConfig('username');
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Response $response): array
    {
        if ($response->successful()) {
            return self::assoc($this->decode($response));
        }

        $this->throwForTransport($response);

        $json = self::assoc($this->decode($response));
        $errors = $this->fieldErrors(self::assoc($json['errors'] ?? []));
        $message = self::str($json['message'] ?? null) ?? 'Sameday rejected the request (HTTP '.$response->status().').';

        throw new ValidationFailed($this->name(), $message.($errors !== [] ? ': '.implode('; ', $errors) : ''), $errors, $response->status(), self::str($json['code'] ?? null));
    }

    /**
     * Symfony form errors: {"children": {"field": {"errors": [...], "children": {...}}}}.
     *
     * @param  array<string, mixed>  $node
     * @return array<string, string>
     */
    private function fieldErrors(array $node, string $path = ''): array
    {
        $found = [];

        foreach ((array) ($node['errors'] ?? []) as $error) {
            if (is_string($error)) {
                $found[$path === '' ? 'error' : $path] = $error;
            }
        }

        foreach (self::assoc($node['children'] ?? []) as $field => $child) {
            $found += $this->fieldErrors(self::assoc($child), $path === '' ? $field : $path.'.'.$field);
        }

        return $found;
    }
}
