<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers\ExpressOne;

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
use Mgknetcom\BgCouriers\Drivers\Concerns\CachesAccessToken;
use Mgknetcom\BgCouriers\Enums\Capability;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

/**
 * Express One Bulgaria REST API v1 (https://system.expressone.bg/api/web/site/documentation).
 *
 * Login is two steps (authorize, then accesstoken); the token goes in the X-Access-Token header.
 * Every answer is {status, message, data}; errors come with HTTP 200, a message and no data.
 * Express One blocks an IP for 30 minutes after more than 60 requests a minute, so whole lists
 * are cached and bg-couriers:sync is the way to refresh them.
 */
class ExpressOneDriver extends AbstractDriver
{
    use CachesAccessToken;

    /** LOCATION_TYPE of a locker (EXOBOX) in list-office. */
    private const LOCKER_TYPE = '4';

    public function name(): string
    {
        return 'expressone';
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

    public function cities(string $query, int $limit = 20): array
    {
        return trim($query) === '' ? [] : self::searchCities($this->allCities(), $query, $limit);
    }

    /** Streets (type 1) and quarters (type 2) of a city, loaded once per city and filtered locally. */
    public function streets(string $cityId, string $query = '', int $limit = 20): array
    {
        $all = $this->remember('streets:'.$cityId, fn (): array => array_map(fn (array $row): Street => new Street(
            courier: $this->name(),
            id: (string) self::str($row['ID'] ?? null),
            name: trim(self::str($row['TYPE_NAME'] ?? null).' '.self::str($row['NAME'] ?? null)),
            cityId: self::str($row['CITY_ID'] ?? null) ?? $cityId,
            type: self::str($row['STREET_TYPE_ID'] ?? null) === '2' ? StreetType::Quarter : StreetType::Street,
            raw: $row,
        ), self::rows($this->post('list-street', ['city_id' => (int) $cityId]))));

        return self::filterStreets($all, $query, $limit);
    }

    public function offices(?string $cityId = null): array
    {
        return $this->officesOfType(OfficeType::Office, $cityId);
    }

    /** EXOBOX lockers. */
    public function lockers(?string $cityId = null): array
    {
        return $this->officesOfType(OfficeType::Locker, $cityId);
    }

    /**
     * calculate-bol prices by destination city, weight, cash on delivery and insurance only.
     */
    public function quote(ShipmentRequest $request): Quote
    {
        $data = self::assoc($this->post('calculate-bol', self::filled([
            'WEIGHT' => $request->totalWeightKg(),
            'COD' => $request->hasCod() ? Money::fromCents((int) $request->codAmountCents) : 0,
            'INSURANCE' => $request->hasDeclaredValue() ? Money::fromCents((int) $request->declaredValueCents) : 0,
            'RECEIVER_COUNTRY_ID' => $this->countryId(),
            'RECEIVER_CITY_ID' => $this->receiverCityId($request->receiver),
            'FIX_HOUR' => 0,
            'RETURN_RECEIPT' => 0,
            'RETURN_DOCUMENTS' => 0,
        ])));

        return new Quote(
            courier: $this->name(),
            priceCents: Money::toCents(self::float($data['TOTAL'] ?? null) ?? 0),
            currency: $this->currency(),
            serviceCode: $request->serviceCode,
            raw: $data,
            delivery: self::amount($data, 'TAX_SERVICE'),
            insuranceFee: self::amount($data, 'TAX_INSURANCE'),
            vatCents: self::amount($data, 'TAX_VAT')?->amountCents,
        );
    }

    /**
     * An amount of the calculate-bol answer. The answer has no cash on delivery fee, so that part
     * stays null.
     *
     * @param  array<string, mixed>  $data
     */
    private static function amount(array $data, string $key): ?PriceLine
    {
        $amount = self::float($data[$key] ?? null);

        return $amount === null ? null : new PriceLine(Money::toCents($amount));
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $payload = self::assoc(array_replace_recursive($this->billOfLading($request), $request->options));
        $data = self::assoc($this->withoutRetries(fn (): mixed => $this->post('create-bol', $payload)));
        $number = self::str($data['BILLOFLADING'] ?? null)
            ?? throw new ValidationFailed($this->name(), 'Express One did not return a bill of lading number.');

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $number,
            parcelIds: [$number],
            price: isset($data['TOTAL']) ? new Quote($this->name(), Money::toCents(self::float($data['TOTAL'])), $this->currency(), raw: $data) : null,
            raw: $data,
        );
    }

    /**
     * print-bol returns the PDF as base64. A4 asks for the "PDF" format, A6 for the "label" format,
     * no size uses the setting of the Express One account.
     */
    public function label(string $trackingNumber, ?PaperSize $size = null): Label
    {
        $size ??= PaperSize::tryFrom(strtoupper((string) self::str($this->config('paper_size'))));
        $data = self::assoc($this->post('print-bol', [
            'bol_id' => $trackingNumber,
            'pdfformat' => match ($size) {
                PaperSize::A4 => 1,
                PaperSize::A6 => 2,
                null => 0,
            },
        ]));

        $pdf = base64_decode((string) self::str($data['LABEL'] ?? null), true);

        if ($pdf === false || $pdf === '') {
            throw new ValidationFailed($this->name(), 'Express One did not return a label.');
        }

        return new Label($this->name(), $trackingNumber, $pdf);
    }

    public function track(string $trackingNumber): array
    {
        $events = array_map(function (array $row): TrackingEvent {
            $text = trim(self::str($row['STATUS_NAME'] ?? null).' '.self::str($row['SUBSTATUS_NAME'] ?? null));

            return new TrackingEvent(
                courier: $this->name(),
                status: self::statusFromText($text),
                description: $text,
                occurredAt: $this->time($row['DATE'] ?? null),
                location: self::str($row['OFFICE'] ?? null) ?? self::str($row['LOCATION'] ?? null),
                code: self::str($row['STATUS_ID'] ?? null),
                raw: $row,
            );
        }, self::rows($this->post('track-bol', ['bol_id' => $trackingNumber])));

        return self::oldestFirst($events);
    }

    public function cancel(string $trackingNumber): void
    {
        $data = self::assoc($this->withoutRetries(fn (): mixed => $this->post('cancel-bol', ['bol_id' => $trackingNumber])));

        if (self::str($data['SUCCESS'] ?? null) !== '1') {
            throw new ValidationFailed($this->name(), 'Express One did not cancel the bill of lading.');
        }
    }

    /**
     * request-courier has no date: Express One plans the visit for the next working window.
     * The time window is sent as "readiness", e.g. "13:00-17:00".
     */
    public function requestPickup(PickupRequest $request): Pickup
    {
        $payload = self::assoc(array_replace_recursive(self::filled([
            'count' => $request->parcels ?? ($request->trackingNumbers !== [] ? count($request->trackingNumbers) : null),
            'weight' => $request->weightKg,
            'readiness' => $request->readyFrom.'-'.$request->readyUntil,
            'take_office_id' => self::str($this->config('sender_object_id')),
        ]), $request->options));

        $data = self::assoc($this->withoutRetries(fn (): mixed => $this->post('request-courier', $payload)));
        $id = self::str($data['REQUEST'] ?? null)
            ?? throw new ValidationFailed($this->name(), 'Express One did not return a courier request id.');

        return new Pickup($this->name(), $id, $request->trackingNumbers, raw: $data);
    }

    /**
     * Raw call to any Express One method. The access token is added for you.
     *
     * @param  array<string, mixed>  $payload
     */
    public function post(string $method, array $payload = []): mixed
    {
        return $this->handle($this->authorized(fn (PendingRequest $http): Response => $http->asJson()->post($method, $payload)));
    }

    protected function syncedLists(): array
    {
        return ['cities' => fn (): array => $this->allCities()] + parent::syncedLists();
    }

    protected function fetchToken(): array
    {
        $authorize = $this->send(fn (PendingRequest $http): Response => $http->asJson()->post('authorize', [
            'username' => $this->requireConfig('username'),
            'password' => $this->requireConfig('password'),
        ]));
        $code = self::str(self::assoc($this->handle($authorize, login: true))['authorization_code'] ?? null)
            ?? throw new AuthenticationFailed($this->name(), 'Express One did not return an authorization code.');

        $access = $this->send(fn (PendingRequest $http): Response => $http->asJson()->post('accesstoken', ['authorization_code' => $code]));
        $data = self::assoc($this->handle($access, login: true));
        $token = self::str($data['access_token'] ?? null)
            ?? throw new AuthenticationFailed($this->name(), 'Express One did not return an access token.');

        return [$token, self::int($data['expires_at'] ?? null, time() + 3600) - time() - 60];
    }

    protected function withAccessToken(PendingRequest $http, string $token): PendingRequest
    {
        return $http->withHeaders(['X-Access-Token' => $token]);
    }

    protected function tokenOwner(): string
    {
        return (string) self::str($this->config('username'));
    }

    protected function tokenRejected(Response $response): bool
    {
        return $response->status() === 401 || (bool) preg_match('/access token/i', (string) self::str($response->json('message')));
    }

    /**
     * Unwraps {status, message, data}. An answer with a message and no data is an error.
     */
    private function handle(Response $response, bool $login = false): mixed
    {
        $this->throwForTransport($response);

        $json = self::assoc($this->decode($response));
        $message = self::str($json['message'] ?? null);
        $data = $json['data'] ?? null;

        if ($message !== null && ($data === null || isset($json['error_code']))) {
            if ($login || preg_match('/token|password|username|парола|потребител/iu', $message)) {
                throw new AuthenticationFailed($this->name(), $message, $response->status(), self::str($json['error_code'] ?? null));
            }

            throw new ValidationFailed($this->name(), $message, [$message], $response->status(), self::str($json['error_code'] ?? null));
        }

        return $data;
    }

    /**
     * @return list<City>
     */
    private function allCities(): array
    {
        return $this->remember('cities', fn (): array => array_map(fn (array $row): City => new City(
            courier: $this->name(),
            id: (string) self::str($row['ID'] ?? null),
            name: (string) self::str($row['NAME'] ?? null),
            postCode: self::str($row['POSTCODE'] ?? null),
            region: self::str($row['DISTRICT'] ?? null),
            municipality: self::str($row['MUNICIPALITY'] ?? null),
            raw: $row,
        ), self::rows($this->post('list-city', ['country_id' => $this->countryId()]))));
    }

    /**
     * @return list<Office>
     */
    private function officesOfType(OfficeType $type, ?string $cityId): array
    {
        $all = $this->remember('offices', fn (): array => array_map(
            $this->mapOffice(...),
            self::rows($this->post('list-office', ['country_id' => $this->countryId()])),
        ));

        return array_values(array_filter($all, fn (Office $office): bool => $office->type === $type && ($cityId === null || $office->cityId === $cityId)));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapOffice(array $row): Office
    {
        // D1 to D5 are Monday to Friday; the documentation lists D6 as Sunday and D7 as Saturday.
        $hours = array_filter([
            'mon' => self::str($row['D1'] ?? null),
            'tue' => self::str($row['D2'] ?? null),
            'wed' => self::str($row['D3'] ?? null),
            'thu' => self::str($row['D4'] ?? null),
            'fri' => self::str($row['D5'] ?? null),
            'sat' => self::str($row['D7'] ?? null),
            'sun' => self::str($row['D6'] ?? null),
        ]);

        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['ID'] ?? null),
            type: self::str($row['LOCATION_TYPE'] ?? null) === self::LOCKER_TYPE ? OfficeType::Locker : OfficeType::Office,
            name: (string) self::str($row['NAME'] ?? null),
            cityId: self::str($row['CITY_ID'] ?? null),
            cityName: self::str($row['CITY_NAME'] ?? null),
            address: self::str($row['ADDRESS'] ?? null),
            latitude: self::float($row['LATITUDE'] ?? null),
            longitude: self::float($row['LONGITUDE'] ?? null),
            workingHours: $hours,
            raw: $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function billOfLading(ShipmentRequest $request): array
    {
        $receiver = $request->receiver;

        return self::filled([
            'RECEIVER_NAME' => $receiver->companyName ?? $receiver->name,
            'RECEIVER_CONTACT_PERSON' => $receiver->companyName !== null ? $receiver->name : null,
            'RECEIVER_PHONE' => Phone::clean($receiver->phone),
            'RECEIVER_EMAIL' => $receiver->email,
            'SEND_OFFICE_ID' => self::str($this->config('sender_object_id')),
            'CONTENT' => $request->contents,
            'WEIGHT' => $request->totalWeightKg(),
            'PACK_COUNT' => count($request->parcels),
            'COD' => $request->hasCod() ? Money::fromCents((int) $request->codAmountCents) : 0,
            'INSURANCE' => $request->hasDeclaredValue() ? Money::fromCents((int) $request->declaredValueCents) : 0,
            'PAYER' => $request->payer === Payer::Receiver ? 1 : 0,
            'RETURN_RECEIPT' => 0,
            'RETURN_DOCUMENTS' => 0,
            'CLIENT_REFERENCE' => $request->reference,
            'PDF_FORMAT' => 1,
        ]) + $this->destination($receiver);
    }

    /**
     * @return array<string, mixed>
     */
    private function destination(Party $receiver): array
    {
        if ($receiver->toOffice()) {
            return ['TAKE_OFFICE_ID' => (int) $receiver->officeId];
        }

        /** @var Address $address */
        $address = $receiver->address;
        $quarter = $address->streetId === null && $address->quarterId !== null;

        return self::filled([
            'RECEIVER_COUNTRY_ID' => $this->countryId(),
            'RECEIVER_CITY_ID' => $address->cityId !== null ? (int) $address->cityId : null,
            'RECEIVER_CITY' => $address->cityName,
            'RECEIVER_PK' => $address->postCode,
            'RECEIVER_STREET' => $quarter ? $address->quarter : $address->street,
            'RECEIVER_STREET_ID' => ($quarter ? $address->quarterId : $address->streetId) !== null ? (int) ($quarter ? $address->quarterId : $address->streetId) : null,
            'RECEIVER_STREET_TYPE' => $quarter ? 2 : 1,
            'RECEIVER_STREET_NO' => $address->streetNo,
            'RECEIVER_BLOCK' => $address->block,
            'RECEIVER_ENTRANCE' => $address->entrance,
            'RECEIVER_FLOOR' => $address->floor,
            'RECEIVER_APARTMENT' => $address->apartment,
            // Required when the street is not picked from the list: then the whole address goes here.
            'RECEIVER_ADDITIONAL_INFO' => $address->streetId === null && $address->quarterId === null ? $address->line() : $address->note,
        ]);
    }

    private function receiverCityId(Party $receiver): int
    {
        if ($receiver->address?->cityId !== null) {
            return (int) $receiver->address->cityId;
        }

        foreach ([...$this->offices(), ...$this->lockers()] as $office) {
            if ($office->id === $receiver->officeId && $office->cityId !== null) {
                return (int) $office->cityId;
            }
        }

        throw new ValidationFailed($this->name(), 'Express One prices by city: give the receiver address a cityId.', ['RECEIVER_CITY_ID' => 'required']);
    }

    private function countryId(): int
    {
        return self::int($this->config('country_id'), 100);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        $value = self::str($value);

        return $value !== null ? CarbonImmutable::parse($value, 'Europe/Sofia') : null;
    }
}
