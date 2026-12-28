<?php

namespace Mgknetcom\BgCouriers\Drivers\Speedy;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Drivers\AbstractDriver;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

/**
 * Speedy Web API v1 (https://api.speedy.bg/web-api.html). DPD Bulgaria and
 * Rapido are part of Speedy now, so this driver covers them too.
 *
 * Credentials go in every JSON body. Errors usually come with HTTP 200 and an
 * "error" object, so every answer is checked for it.
 */
class SpeedyDriver extends AbstractDriver
{
    public function name(): string
    {
        return 'speedy';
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

        $filter = ctype_digit($query) ? ['postCode' => $query] : ['name' => $query];
        $data = $this->call('location/site', ['countryId' => $this->countryId()] + $filter);

        $cities = array_map(fn (array $site): City => new City(
            courier: $this->name(),
            id: (string) self::str($site['id'] ?? null),
            name: (string) self::str($site['name'] ?? null),
            nameEn: self::str($site['nameEn'] ?? null),
            postCode: self::str($site['postCode'] ?? null),
            region: self::str($site['region'] ?? null),
            municipality: self::str($site['municipality'] ?? null),
            raw: $site,
        ), self::rows($data['sites'] ?? []));

        return array_slice($cities, 0, $limit);
    }

    public function offices(?string $cityId = null): array
    {
        return $this->officesOfType(OfficeType::Office, $cityId);
    }

    public function lockers(?string $cityId = null): array
    {
        return $this->officesOfType(OfficeType::Locker, $cityId);
    }

    public function quote(ShipmentRequest $request): Quote
    {
        $serviceId = $this->serviceId($request);

        $payload = [
            'recipient' => $this->calculationRecipient($request->receiver),
            'service' => array_filter([
                'serviceIds' => [$serviceId],
                'autoAdjustPickupDate' => true,
                'additionalServices' => $this->additionalServices($request),
            ]),
            'content' => [
                'parcelsCount' => count($request->parcels),
                'totalWeight' => $request->totalWeightKg(),
            ],
            'payment' => $this->payment($request),
        ];

        $sender = $this->calculationSender($request->sender);

        if ($sender !== []) {
            $payload['sender'] = $sender;
        }

        $data = $this->call('calculate', self::assoc(array_replace_recursive($payload, $request->options)));
        $calculation = self::rows($data['calculations'] ?? [])[0] ?? [];

        $this->throwIfError(self::assoc($calculation['error'] ?? null));

        return $this->mapQuote($calculation, (string) $serviceId);
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $serviceId = $this->serviceId($request);

        $payload = array_filter([
            'sender' => $this->shipmentSender($request->sender),
            'recipient' => $this->shipmentRecipient($request->receiver),
            'service' => array_filter([
                'serviceId' => $serviceId,
                'autoAdjustPickupDate' => true,
                'additionalServices' => $this->additionalServices($request),
            ]),
            'content' => $this->content($request),
            'payment' => $this->payment($request),
            'ref1' => $request->reference,
        ], fn (mixed $value): bool => $value !== null && $value !== []);

        $data = $this->call('shipment', self::assoc(array_replace_recursive($payload, $request->options)));
        $id = self::str($data['id'] ?? null);

        if ($id === null) {
            throw new ValidationFailed($this->name(), 'Speedy did not return a shipment id.');
        }

        $parcelIds = array_values(array_filter(array_map(
            fn (array $parcel): ?string => self::str($parcel['id'] ?? null),
            self::rows($data['parcels'] ?? []),
        )));

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $id,
            parcelIds: $parcelIds === [] ? [$id] : $parcelIds,
            price: isset($data['price']) ? $this->mapQuote($data, (string) $serviceId) : null,
            raw: $data,
        );
    }

    public function label(string $trackingNumber): Label
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->accept('application/pdf, application/json')
            ->asJson()
            ->post('print', $this->auth() + [
                'format' => 'pdf',
                'paperSize' => $this->config('paper_size', 'A6'),
                'parcels' => [['parcel' => ['id' => $trackingNumber]]],
            ]));

        if (str_contains((string) $response->header('Content-Type'), 'json') || ! $response->successful()) {
            $this->handle($response);

            throw new ValidationFailed($this->name(), 'Speedy did not return a PDF label.');
        }

        return new Label($this->name(), $trackingNumber, $response->body());
    }

    public function track(string $trackingNumber): array
    {
        $data = $this->call('track', ['parcels' => [['id' => $trackingNumber]]]);
        $parcel = self::rows($data['parcels'] ?? [])[0] ?? [];

        $this->throwIfError(self::assoc($parcel['error'] ?? null));

        return array_map(fn (array $operation): TrackingEvent => new TrackingEvent(
            courier: $this->name(),
            status: $this->mapStatus(is_numeric($operation['operationCode'] ?? null) ? (int) $operation['operationCode'] : null),
            description: (string) self::str($operation['description'] ?? null),
            occurredAt: is_string($operation['dateTime'] ?? null) ? CarbonImmutable::parse($operation['dateTime']) : null,
            location: self::str($operation['place'] ?? null),
            code: self::str($operation['operationCode'] ?? null),
            raw: $operation,
        ), self::rows($parcel['operations'] ?? []));
    }

    public function cancel(string $trackingNumber): void
    {
        $this->call('shipment/cancel', [
            'shipmentId' => $trackingNumber,
            'comment' => 'Cancelled by the sender.',
        ]);
    }

    /**
     * Raw call to any Speedy method. Credentials are added for you.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $path, array $payload = [], ?int $timeout = null): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->asJson()
            ->post(ltrim($path, '/'), $this->auth() + $payload), $timeout);

        return $this->handle($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function auth(): array
    {
        return array_filter([
            'userName' => $this->requireConfig('username'),
            'password' => $this->requireConfig('password'),
            'language' => $this->config('language', 'BG'),
            'clientSystemId' => is_numeric($this->config('client_system_id')) ? (int) $this->config('client_system_id') : null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Response $response): array
    {
        if ($response->serverError()) {
            throw new CourierUnavailable($this->name(), 'Speedy answered with HTTP '.$response->status().'.', $response->status());
        }

        $json = self::assoc($response->json());

        if (in_array($response->status(), [401, 403], true)) {
            throw new AuthenticationFailed($this->name(), 'Speedy rejected the username or password.', $response->status());
        }

        $this->throwIfError(self::assoc($json['error'] ?? null), $response->status());

        if (! $response->successful()) {
            throw new ValidationFailed($this->name(), 'Speedy rejected the request (HTTP '.$response->status().').', status: $response->status());
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $error
     */
    private function throwIfError(array $error, ?int $status = null): void
    {
        if ($error === []) {
            return;
        }

        $message = (string) (self::str($error['message'] ?? null) ?? 'Speedy rejected the request.');
        $code = self::str($error['code'] ?? null);

        if (preg_match('/password|парола|user ?name|потребител|not authori[sz]ed|authenticat/iu', $message)) {
            throw new AuthenticationFailed($this->name(), 'Speedy rejected the username or password.', $status, $code);
        }

        $field = self::str($error['component'] ?? null) ?? self::str($error['context'] ?? null);

        throw new ValidationFailed($this->name(), $message, $field !== null ? [$field => $message] : [$message], $status, $code);
    }

    /**
     * @return list<Office>
     */
    private function officesOfType(OfficeType $type, ?string $cityId): array
    {
        $all = $this->remember('offices:'.($cityId ?? 'all'), function () use ($cityId): array {
            $payload = ['countryId' => $this->countryId()];

            if ($cityId !== null) {
                $payload['siteId'] = (int) $cityId;
            }

            return array_map($this->mapOffice(...), self::rows($this->call('location/office', $payload, $this->listTimeout())['offices'] ?? []));
        });

        return array_values(array_filter($all, fn (Office $office): bool => $office->type === $type));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapOffice(array $row): Office
    {
        $address = self::assoc($row['address'] ?? []);
        $hours = [];
        $full = $this->range($row['workingTimeFrom'] ?? null, $row['workingTimeTo'] ?? null);
        $half = $this->range($row['workingTimeHalfFrom'] ?? null, $row['workingTimeHalfTo'] ?? null);
        $off = $this->range($row['workingTimeDayOffFrom'] ?? null, $row['workingTimeDayOffTo'] ?? null);

        if ($full !== null) {
            $hours = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], $full);
        }

        if ($half !== null) {
            $hours['sat'] = $half;
        }

        if ($off !== null) {
            $hours['sun'] = $off;
        }

        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['id'] ?? null),
            type: ($row['type'] ?? null) === 'APT' ? OfficeType::Locker : OfficeType::Office,
            name: (string) self::str($row['name'] ?? null),
            cityId: self::str($row['siteId'] ?? null) ?? self::str($address['siteId'] ?? null),
            cityName: self::str($address['siteName'] ?? null),
            postCode: self::str($address['postCode'] ?? null),
            address: self::str($address['fullAddressString'] ?? null) ?? self::str($address['localAddressString'] ?? null),
            latitude: self::float($address['y'] ?? null),
            longitude: self::float($address['x'] ?? null),
            workingHours: $hours,
            raw: $row,
        );
    }

    private function range(mixed $from, mixed $to): ?string
    {
        $from = self::str($from);
        $to = self::str($to);

        return $from !== null && $to !== null ? $from.'-'.$to : null;
    }

    /**
     * @param  array<string, mixed>  $row  a calculation result or a create shipment answer
     */
    private function mapQuote(array $row, string $serviceCode): Quote
    {
        $price = self::assoc($row['price'] ?? []);
        $deadline = self::str($row['deliveryDeadline'] ?? null);

        return new Quote(
            courier: $this->name(),
            priceCents: Money::toCents(self::float($price['total'] ?? null)),
            currency: self::str($price['currency'] ?? null) ?? $this->currency(),
            serviceCode: $serviceCode,
            expectedDelivery: $deadline !== null ? CarbonImmutable::parse($deadline)->toDateString() : null,
            raw: $row,
        );
    }

    /**
     * Operation codes from Appendix 1 of the Speedy Web API documentation.
     */
    private function mapStatus(?int $code): TrackingStatus
    {
        return match ($code) {
            148 => TrackingStatus::Created,
            1, 2, 11, 21, 38, 39, 115, 116, 152, 176, 217 => TrackingStatus::InTransit,
            12 => TrackingStatus::OutForDelivery,
            134, 1134 => TrackingStatus::ReadyForPickup,
            -14 => TrackingStatus::Delivered,
            44, 69, 136, 164, 169, 181, 190 => TrackingStatus::FailedAttempt,
            111, 123, 124 => TrackingStatus::Returned,
            121, 128 => TrackingStatus::Cancelled,
            default => TrackingStatus::Unknown,
        };
    }

    private function countryId(): int
    {
        return self::int($this->config('country_id'), 100);
    }

    private function serviceId(ShipmentRequest $request): int
    {
        return self::int($request->serviceCode ?? $this->config('service_id'), 505);
    }

    /**
     * @return array<string, mixed>
     */
    private function additionalServices(ShipmentRequest $request): array
    {
        $services = [];

        if ($request->hasCod()) {
            $services['cod'] = [
                'amount' => Money::fromCents((int) $request->codAmountCents),
                'currencyCode' => $request->currency,
            ];
        }

        if ($request->hasDeclaredValue()) {
            $services['declaredValue'] = [
                'amount' => Money::fromCents((int) $request->declaredValueCents),
            ];
        }

        return $services;
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(ShipmentRequest $request): array
    {
        return ['courierServicePayer' => $request->payer === Payer::Sender ? 'SENDER' : 'RECIPIENT'];
    }

    /**
     * @return array<string, mixed>
     */
    private function content(ShipmentRequest $request): array
    {
        $content = [
            'contents' => mb_substr($request->contents, 0, 100),
            'package' => $this->config('package', 'BOX'),
        ];

        $withSizes = array_filter($request->parcels, fn ($parcel): bool => $parcel->widthCm !== null);

        if (count($request->parcels) === 1 && $withSizes === []) {
            return $content + [
                'parcelsCount' => 1,
                'totalWeight' => $request->totalWeightKg(),
            ];
        }

        $content['parcels'] = array_map(fn ($parcel, int $index): array => array_filter([
            'seqNo' => $index + 1,
            'weight' => $parcel->weightKg,
            'ref1' => $parcel->reference,
            'size' => $parcel->widthCm !== null ? [
                'width' => $parcel->widthCm,
                'height' => $parcel->heightCm,
                'depth' => $parcel->lengthCm,
            ] : null,
        ], fn (mixed $value): bool => $value !== null), $request->parcels, array_keys($request->parcels));

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function contact(Party $party): array
    {
        $contact = [
            'phone1' => ['number' => Phone::clean($party->phone)],
            'privatePerson' => $party->companyName === null,
            'clientName' => $party->companyName ?? $party->name,
        ];

        if ($party->companyName !== null) {
            $contact['contactName'] = $party->name;
        }

        if ($party->email !== null) {
            $contact['email'] = $party->email;
        }

        return $contact;
    }

    /**
     * @return array<string, mixed>
     */
    private function shipmentSender(Party $sender): array
    {
        $clientId = $this->config('client_id');

        $data = is_numeric($clientId)
            ? ['clientId' => (int) $clientId, 'phone1' => ['number' => Phone::clean($sender->phone)]]
            : $this->contact($sender);

        if ($sender->toOffice()) {
            $data['dropoffOfficeId'] = (int) $sender->officeId;
        } elseif (! is_numeric($clientId) && $sender->address !== null) {
            $data['address'] = $this->address($sender->address);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function shipmentRecipient(Party $receiver): array
    {
        $data = $this->contact($receiver);

        if ($receiver->toOffice()) {
            $data['pickupOfficeId'] = (int) $receiver->officeId;
        } elseif ($receiver->address !== null) {
            $data['address'] = $this->address($receiver->address);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function calculationSender(Party $sender): array
    {
        if ($sender->toOffice()) {
            return ['dropoffOfficeId' => (int) $sender->officeId];
        }

        if (is_numeric($this->config('client_id'))) {
            return ['clientId' => (int) $this->config('client_id')];
        }

        return $sender->address !== null
            ? ['privatePerson' => $sender->companyName === null, 'addressLocation' => $this->location($sender->address)]
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function calculationRecipient(Party $receiver): array
    {
        if ($receiver->toOffice()) {
            return ['privatePerson' => $receiver->companyName === null, 'pickupOfficeId' => (int) $receiver->officeId];
        }

        /** @var Address $address */
        $address = $receiver->address;

        return ['privatePerson' => $receiver->companyName === null, 'addressLocation' => $this->location($address)];
    }

    /**
     * @return array<string, mixed>
     */
    private function location(Address $address): array
    {
        if ($address->cityId !== null) {
            return ['countryId' => $this->countryId(), 'siteId' => (int) $address->cityId];
        }

        return array_filter([
            'countryId' => $this->countryId(),
            'siteName' => $address->cityName,
            'postCode' => $address->postCode,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function address(Address $address): array
    {
        return array_filter($this->location($address) + [
            'streetName' => $address->street,
            'streetNo' => $address->streetNo,
            'complexName' => $address->quarter,
            'addressNote' => $address->details,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
