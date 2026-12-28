<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers\Econt;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mgknetcom\BgCouriers\Data\Address;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Office;
use Mgknetcom\BgCouriers\Data\Party;
use Mgknetcom\BgCouriers\Data\Pickup;
use Mgknetcom\BgCouriers\Data\PickupRequest;
use Mgknetcom\BgCouriers\Data\PriceLine;
use Mgknetcom\BgCouriers\Data\Quote;
use Mgknetcom\BgCouriers\Data\Shipment;
use Mgknetcom\BgCouriers\Data\ShipmentRequest;
use Mgknetcom\BgCouriers\Data\Street;
use Mgknetcom\BgCouriers\Data\TrackingEvent;
use Mgknetcom\BgCouriers\Drivers\AbstractDriver;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Enums\TrackingStatus;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\CourierUnavailable;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

/**
 * Econt JSON API (https://ee.econt.com/services/). Every call is a POST with
 * Basic auth. Errors come back with HTTP 517 and a nested Error object.
 */
class EcontDriver extends AbstractDriver
{
    /** HTTP status Econt uses for business errors. Not retried. */
    private const ERROR_STATUS = 517;

    private const TIMEZONE = 'Europe/Sofia';

    public function name(): string
    {
        return 'econt';
    }

    public function capabilities(): array
    {
        return [
            Capability::Cities,
            Capability::Streets,
            Capability::Offices,
            Capability::Lockers,
            Capability::Quote,
            Capability::CreateShipment,
            Capability::Label,
            Capability::Tracking,
            Capability::Cancel,
            Capability::Pickup,
        ];
    }

    protected function baseUrl(): string
    {
        return $this->urlFor();
    }

    protected function shouldRetry(Response $response): bool
    {
        return $response->serverError() && $response->status() !== self::ERROR_STATUS;
    }

    public function cities(string $query, int $limit = 20): array
    {
        return trim($query) === '' ? [] : self::searchCities($this->allCities(), $query, $limit);
    }

    public function offices(?string $cityId = null): array
    {
        return $this->filterOffices(OfficeType::Office, $cityId);
    }

    public function lockers(?string $cityId = null): array
    {
        return $this->filterOffices(OfficeType::Locker, $cityId);
    }

    public function quote(ShipmentRequest $request): Quote
    {
        $data = $this->call('Shipments/LabelService.createLabel.json', [
            'label' => $this->buildLabel($request),
            'mode' => 'calculate',
        ]);

        return $this->mapQuote(self::assoc($data['label'] ?? []), $request->serviceCode);
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $label = $this->buildLabel($request);
        $data = $this->withoutRetries(fn (): array => $this->call('Shipments/LabelService.createLabel.json', [
            'label' => $label,
            'mode' => 'create',
        ]));

        $label = self::assoc($data['label'] ?? []);
        $number = self::str($label['shipmentNumber'] ?? null);

        if ($number === null) {
            throw new ValidationFailed($this->name(), 'Econt did not return a shipment number.');
        }

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $number,
            parcelIds: [$number],
            price: $this->mapQuote($label, $request->serviceCode),
            labelUrl: self::str($label['pdfURL'] ?? null),
            raw: $data,
        );
    }

    protected function syncedLists(): array
    {
        return ['cities' => fn (): array => $this->allCities()] + parent::syncedLists();
    }

    /** Streets and quarters of a city, from getStreets and getQuarters, cached per city. */
    public function streets(string $cityId, string $query = '', int $limit = 20): array
    {
        $all = $this->remember('streets:'.$cityId, function () use ($cityId): array {
            $streets = $this->call('Nomenclatures/NomenclaturesService.getStreets.json', ['cityID' => (int) $cityId]);
            $quarters = $this->call('Nomenclatures/NomenclaturesService.getQuarters.json', ['cityID' => (int) $cityId]);

            return [
                ...array_map(fn (array $row): Street => $this->mapStreet($row, StreetType::Street, $cityId), self::rows($streets['streets'] ?? [])),
                ...array_map(fn (array $row): Street => $this->mapStreet($row, StreetType::Quarter, $cityId), self::rows($quarters['quarters'] ?? [])),
            ];
        });

        return self::filterStreets($all, $query, $limit);
    }

    /**
     * Econt needs the contact (name, phone and address) of the place to visit.
     */
    public function requestPickup(PickupRequest $request): Pickup
    {
        $contact = $request->contact;

        if ($contact === null || $contact->address === null) {
            throw new ValidationFailed($this->name(), 'Econt needs a contact with an address for a courier request.', ['senderAddress' => 'required']);
        }

        $payload = self::filled([
            'requestTimeFrom' => $request->from(),
            'requestTimeTo' => $request->until(),
            'shipmentType' => strtoupper((string) self::str($this->config('shipment_type', 'pack'))),
            'shipmentPackCount' => $request->parcels,
            'shipmentWeight' => $request->weightKg,
            'senderClient' => $this->client($contact),
            'senderAddress' => $this->place('sender', $contact)['senderAddress'] ?? [],
            'attachShipments' => $request->trackingNumbers,
        ]);

        $payload = self::assoc(array_replace_recursive($payload, $request->options));
        $data = $this->withoutRetries(fn (): array => $this->call('Shipments/ShipmentService.requestCourier.json', $payload));
        $id = self::str($data['courierRequestID'] ?? null);

        if ($id === null) {
            throw new ValidationFailed($this->name(), 'Econt did not return a courier request id.');
        }

        return new Pickup($this->name(), $id, $request->trackingNumbers, $request->from(), $request->until(), $data);
    }

    /** Econt prints its own label format, so the paper size is not used. */
    public function label(string $trackingNumber, ?PaperSize $size = null): Label
    {
        $status = $this->status($trackingNumber);
        $url = self::str($status['pdfURL'] ?? null);

        if ($url === null) {
            throw new ValidationFailed($this->name(), 'Econt has no label for this shipment.');
        }

        $response = $this->send(fn (PendingRequest $http): Response => $http->accept('application/pdf')->get($url));

        if (! $response->successful()) {
            throw new CourierUnavailable($this->name(), 'Could not download the label.', $response->status());
        }

        return new Label($this->name(), $trackingNumber, $response->body());
    }

    public function track(string $trackingNumber): array
    {
        $status = $this->status($trackingNumber);

        $events = array_map(fn (array $event): TrackingEvent => new TrackingEvent(
            courier: $this->name(),
            status: $this->mapStatus(self::str($event['destinationType'] ?? null)),
            description: (string) (self::str($event['destinationDetails'] ?? null) ?? self::str($event['destinationDetailsEn'] ?? null) ?? ''),
            occurredAt: $this->time($event['time'] ?? null),
            location: self::str($event['officeName'] ?? null) ?? self::str($event['cityName'] ?? null),
            code: self::str($event['destinationType'] ?? null),
            raw: $event,
        ), self::rows($status['trackingEvents'] ?? []));

        return self::oldestFirst($events);
    }

    public function cancel(string $trackingNumber): void
    {
        $data = $this->withoutRetries(fn (): array => $this->call('Shipments/LabelService.deleteLabels.json', [
            'shipmentNumbers' => [$trackingNumber],
        ]));

        foreach (self::rows($data['results'] ?? []) as $result) {
            $error = self::assoc($result['error'] ?? null);

            if ($error !== []) {
                $messages = $this->messages($error);

                throw new ValidationFailed($this->name(), $messages[0] ?? 'Econt could not cancel the shipment.', $messages, courierCode: self::str($error['type'] ?? null));
            }
        }
    }

    /**
     * Raw call to any Econt method, for operations this package does not wrap.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function call(string $method, array $payload = [], ?int $timeout = null): array
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http
            ->withBasicAuth($this->requireConfig('username'), $this->requireConfig('password'))
            ->asJson()
            ->post(ltrim($method, '/'), $payload === [] ? (object) [] : $payload), $timeout);

        return $this->handle($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Response $response): array
    {
        $json = self::assoc($this->decode($response));

        if ($response->successful()) {
            return $json;
        }

        if ($response->status() !== self::ERROR_STATUS && ! isset($json['type'])) {
            $this->throwForTransport($response, authStatuses: false);
        }

        $messages = $this->messages($json);
        $message = $messages[0] ?? 'Econt rejected the request (HTTP '.$response->status().').';
        $type = self::str($json['type'] ?? null);

        if ($response->status() === 401 || $this->looksLikeAuthError($message)) {
            throw new AuthenticationFailed($this->name(), 'Econt rejected the username or password.', $response->status(), $type);
        }

        throw new ValidationFailed($this->name(), implode(' ', $messages) ?: $message, $messages, $response->status(), $type);
    }

    private function looksLikeAuthError(string $message): bool
    {
        return (bool) preg_match('/парола|password|потребителско име|not authori[sz]ed/iu', $message);
    }

    /**
     * Econt nests errors: the useful text is usually in the deepest innerErrors.
     *
     * @param  array<string, mixed>  $error
     * @return list<string>
     */
    private function messages(array $error, string $prefix = ''): array
    {
        $message = trim((string) self::str($error['message'] ?? null));
        $path = trim($prefix.' '.$message);
        $inner = self::rows($error['innerErrors'] ?? []);

        if ($inner === []) {
            return $path === '' ? [] : [$path];
        }

        $messages = [];

        foreach ($inner as $child) {
            array_push($messages, ...$this->messages($child, $path));
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function status(string $trackingNumber): array
    {
        $data = $this->call('Shipments/ShipmentService.getShipmentStatuses.json', [
            'shipmentNumbers' => [$trackingNumber],
        ]);

        $row = self::rows($data['shipmentStatuses'] ?? [])[0] ?? [];
        $error = self::assoc($row['error'] ?? null);

        if ($error !== []) {
            $messages = $this->messages($error);

            throw new ValidationFailed($this->name(), $messages[0] ?? 'Unknown shipment.', $messages, courierCode: self::str($error['type'] ?? null));
        }

        $status = self::assoc($row['status'] ?? null);

        if ($status === []) {
            throw new ValidationFailed($this->name(), 'Unknown shipment.');
        }

        return $status;
    }

    /**
     * @return list<City>
     */
    private function allCities(): array
    {
        return $this->remember('cities:BGR', function (): array {
            $data = $this->call('Nomenclatures/NomenclaturesService.getCities.json', ['countryCode' => 'BGR'], $this->listTimeout());

            return array_map(function (array $row): City {
                unset($row['servingOffices']);

                return new City(
                    courier: $this->name(),
                    id: (string) self::str($row['id'] ?? null),
                    name: (string) self::str($row['name'] ?? null),
                    nameEn: self::str($row['nameEn'] ?? null),
                    postCode: self::str($row['postCode'] ?? null),
                    region: self::str($row['regionName'] ?? null),
                    countryCode: (string) (self::str(self::assoc($row['country'] ?? [])['code2'] ?? null) ?? 'BG'),
                    raw: $row,
                );
            }, self::rows($data['cities'] ?? []));
        });
    }

    /**
     * @return list<Office>
     */
    private function allOffices(): array
    {
        return $this->remember('offices:BGR', function (): array {
            $data = $this->call('Nomenclatures/NomenclaturesService.getOffices.json', ['countryCode' => 'BGR'], $this->listTimeout());

            return array_map($this->mapOffice(...), self::rows($data['offices'] ?? []));
        });
    }

    /**
     * @return list<Office>
     */
    private function filterOffices(OfficeType $type, ?string $cityId): array
    {
        return array_values(array_filter(
            $this->allOffices(),
            fn (Office $office): bool => $office->type === $type && ($cityId === null || $office->cityId === $cityId),
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapOffice(array $row): Office
    {
        $address = self::assoc($row['address'] ?? []);
        $city = self::assoc($address['city'] ?? []);
        $location = self::assoc($address['location'] ?? []);

        $hours = self::weekHours(
            $this->hours($row['normalBusinessHoursFrom'] ?? null, $row['normalBusinessHoursTo'] ?? null),
            $this->hours($row['halfDayBusinessHoursFrom'] ?? null, $row['halfDayBusinessHoursTo'] ?? null),
        );

        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['code'] ?? null),
            type: ($row['isAPS'] ?? false) === true ? OfficeType::Locker : OfficeType::Office,
            name: (string) self::str($row['name'] ?? null),
            cityId: self::str($city['id'] ?? null),
            cityName: self::str($city['name'] ?? null),
            postCode: self::str($city['postCode'] ?? null),
            address: self::str($address['fullAddress'] ?? null),
            latitude: self::float($location['latitude'] ?? null),
            longitude: self::float($location['longitude'] ?? null),
            workingHours: $hours,
            raw: $row,
        );
    }

    private function hours(mixed $from, mixed $to): ?string
    {
        $start = $this->time($from);
        $end = $this->time($to);

        return $start && $end ? $start->format('H:i').'-'.$end->format('H:i') : null;
    }

    private function time(mixed $milliseconds): ?CarbonImmutable
    {
        if (! is_numeric($milliseconds)) {
            return null;
        }

        return CarbonImmutable::createFromTimestampMs((float) $milliseconds)->setTimezone(self::TIMEZONE);
    }

    /**
     * @param  array<string, mixed>  $label
     */
    private function mapQuote(array $label, ?string $serviceCode): Quote
    {
        $expected = $this->time($label['expectedDeliveryDate'] ?? null);
        $currency = self::str($label['currency'] ?? null) ?? $this->currency();
        $services = self::rows($label['services'] ?? []);

        return new Quote(
            courier: $this->name(),
            priceCents: Money::toCents(self::float($label['totalPrice'] ?? null)),
            currency: $currency,
            serviceCode: $serviceCode,
            expectedDelivery: $expected?->toDateString(),
            raw: $label,
            delivery: $this->servicePrice($services, 'C', $currency),
            codFee: $this->servicePrice($services, 'CD', $currency),
            insuranceFee: $this->servicePrice($services, 'OC', $currency),
        );
    }

    /**
     * The sum of the label's service lines of one type: C is the courier service, CD the cash on
     * delivery fee and OC the declared value. Null when there is no such line in the quote currency.
     *
     * @param  list<array<string, mixed>>  $services
     */
    private function servicePrice(array $services, string $type, string $currency): ?PriceLine
    {
        $cents = null;

        foreach ($services as $service) {
            $lineCurrency = self::str($service['currency'] ?? null) ?? $currency;

            if (self::str($service['type'] ?? null) === $type && strcasecmp($lineCurrency, $currency) === 0) {
                $cents = ($cents ?? 0) + Money::toCents(self::float($service['price'] ?? null));
            }
        }

        return $cents === null ? null : new PriceLine($cents);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapStreet(array $row, StreetType $type, string $cityId): Street
    {
        return new Street(
            courier: $this->name(),
            id: (string) self::str($row['id'] ?? null),
            name: (string) self::str($row['name'] ?? null),
            cityId: self::str($row['cityID'] ?? null) ?? $cityId,
            type: $type,
            nameEn: self::str($row['nameEn'] ?? null),
            raw: $row,
        );
    }

    private function mapStatus(?string $type): TrackingStatus
    {
        return match ($type) {
            'prepared' => TrackingStatus::Created,
            'courier', 'courier_direction', 'office', 'arrival_departure_from_hub', 'in_pickup_courier',
            'in_pickup_office', 'instruction', 'redirect' => TrackingStatus::InTransit,
            'in_delivery_courier' => TrackingStatus::OutForDelivery,
            'in_delivery_office' => TrackingStatus::AtOffice,
            'client' => TrackingStatus::Delivered,
            'first_try', 'second_try', 'failed_delivery' => TrackingStatus::FailedAttempt,
            'return', 'is_returning_to_sender', 'returned_to_sender' => TrackingStatus::Returned,
            'destroy' => TrackingStatus::Cancelled,
            default => TrackingStatus::Unknown,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLabel(ShipmentRequest $request): array
    {
        $label = [
            'senderClient' => $this->client($request->sender),
            'receiverClient' => $this->client($request->receiver),
            'packCount' => count($request->parcels),
            'shipmentType' => $this->config('shipment_type', 'pack'),
            'weight' => $request->totalWeightKg(),
            'shipmentDescription' => $request->contents,
        ];

        $label += $this->place('sender', $request->sender);
        $label += $this->place('receiver', $request->receiver);

        if ($request->reference !== null) {
            $label['orderNumber'] = $request->reference;
        }

        if ($request->receiver->email !== null) {
            $label['emailOnDelivery'] = $request->receiver->email;
        }

        $services = [];

        if ($request->hasCod()) {
            $services['cdAmount'] = Money::fromCents((int) $request->codAmountCents);
            $services['cdType'] = 'get';
            $services['cdCurrency'] = $request->currency;

            if (($agreement = self::str($this->config('cd_agreement'))) !== null) {
                $services['cdPayOptionsTemplate'] = $agreement;
            }
        }

        if ($request->hasDeclaredValue()) {
            $services['declaredValueAmount'] = Money::fromCents((int) $request->declaredValueCents);
            $services['declaredValueCurrency'] = $request->currency;
        }

        if ($services !== []) {
            $label['services'] = $services;
        }

        if ($request->payer === Payer::Sender) {
            $label['paymentSenderMethod'] = $this->config('sender_payment_method', 'cash');
        } else {
            $label['paymentReceiverMethod'] = 'cash';
        }

        $dimensions = $request->parcels[0];

        if (count($request->parcels) === 1 && $dimensions->lengthCm && $dimensions->widthCm && $dimensions->heightCm) {
            $label['shipmentDimensionsL'] = $dimensions->lengthCm;
            $label['shipmentDimensionsW'] = $dimensions->widthCm;
            $label['shipmentDimensionsH'] = $dimensions->heightCm;
        }

        /** @var array<string, mixed> */
        return array_replace_recursive($label, $request->options);
    }

    /**
     * @return array<string, mixed>
     */
    private function client(Party $party): array
    {
        $client = [
            'name' => $party->companyName ?? $party->name,
            'phones' => [Phone::clean($party->phone)],
        ];

        if ($party->companyName !== null) {
            $client['juridicalEntity'] = true;
            $client['molName'] = $party->name;
        }

        if ($party->email !== null) {
            $client['email'] = $party->email;
        }

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    private function place(string $side, Party $party): array
    {
        if ($party->toOffice()) {
            return [$side.'OfficeCode' => $party->officeId];
        }

        /** @var Address $address */
        $address = $party->address;

        $city = $address->cityId !== null
            ? ['id' => (int) $address->cityId]
            : self::filled([
                'name' => $address->cityName,
                'postCode' => $address->postCode,
                'country' => ['code2' => $address->countryCode],
            ]);

        return [$side.'Address' => self::filled([
            'city' => $city,
            'quarter' => $address->quarter,
            'street' => $address->street,
            'num' => $address->streetNo,
            'other' => $address->details(),
        ])];
    }
}
