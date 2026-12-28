<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Drivers\Evropat;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mgknetcom\BgCouriers\Data\City;
use Mgknetcom\BgCouriers\Data\Label;
use Mgknetcom\BgCouriers\Data\Limits;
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
use Mgknetcom\BgCouriers\Enums\Destination;
use Mgknetcom\BgCouriers\Enums\OfficeType;
use Mgknetcom\BgCouriers\Enums\PaperSize;
use Mgknetcom\BgCouriers\Enums\Payer;
use Mgknetcom\BgCouriers\Enums\StreetType;
use Mgknetcom\BgCouriers\Exceptions\AuthenticationFailed;
use Mgknetcom\BgCouriers\Exceptions\ValidationFailed;
use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;

/**
 * Evropat 2000 API v2 (https://api.evropat.com). Every call is a POST with the API key ("clientKey")
 * in the JSON body. Answers are {error, errorMessage, response}; errors come with HTTP 200 and a code
 * such as INVALID_RECIPIENT_PHONE. Evropat delivers to its offices and to addresses in Bulgaria.
 */
class EvropatDriver extends AbstractDriver
{
    private const SHIPMENT_TYPE_PARCELS = 2;

    private const MIN_WEIGHT_KG = 0.5;

    public function name(): string
    {
        return 'evropat';
    }

    public function capabilities(): array
    {
        return [
            Capability::Cities,
            Capability::Streets,
            Capability::Offices,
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

    /** Offices and addresses, up to 10 parcels and 2000 kg per shipment. */
    public function limits(): Limits
    {
        return new Limits(destinations: [Destination::Office, Destination::Address], maxWeightKg: 2000.0, maxParcels: 10);
    }

    /** Evropat searches by part of the name or post code itself. */
    public function cities(string $query, int $limit = 20): array
    {
        if (trim($query) === '') {
            return [];
        }

        return array_map(fn (array $row): City => new City(
            courier: $this->name(),
            id: (string) self::str($row['destinationID'] ?? null),
            name: (string) self::str($row['destinationName'] ?? null),
            nameEn: self::str($row['destinationNameInEnglish'] ?? null),
            postCode: self::str($row['destinationPostCode'] ?? null),
            region: self::str($row['destinationProvince'] ?? null),
            raw: $row,
        ), self::rows($this->call('getdestinations', ['prefix' => trim($query), 'limit' => max(1, $limit)])));
    }

    public function streets(string $cityId, string $query = '', int $limit = 20): array
    {
        return array_map(fn (array $row): Street => new Street(
            courier: $this->name(),
            id: (string) self::str($row['addressID'] ?? null),
            name: (string) (self::str($row['addressFull'] ?? null) ?? self::str($row['address'] ?? null)),
            cityId: self::str($row['destinationID'] ?? null) ?? $cityId,
            type: preg_match('/^(кв|ж\.?к)/u', (string) self::str($row['typeName'] ?? null)) ? StreetType::Quarter : StreetType::Street,
            raw: $row,
        ), self::rows($this->call('getaddresses', self::filled([
            'destinationID' => (int) $cityId,
            'prefix' => trim($query),
            'limit' => max(1, $limit),
        ]))));
    }

    public function offices(?string $cityId = null): array
    {
        $all = $this->remember('offices', fn (): array => array_map(
            $this->mapOffice(...),
            self::rows($this->call('getoffices', ['limit' => -1], $this->listTimeout())),
        ));

        return array_values(array_filter($all, fn (Office $office): bool => $cityId === null || $office->cityId === $cityId));
    }

    public function quote(ShipmentRequest $request): Quote
    {
        $payload = self::filled([
            'fromDestID' => $this->destinationOf($request->sender, 'sender'),
            'toDestID' => $this->destinationOf($request->receiver, 'receiver'),
            'weight' => max(self::MIN_WEIGHT_KG, $request->totalWeightKg()),
            'shipmentType' => self::SHIPMENT_TYPE_PARCELS,
            'payer' => $request->payer === Payer::Receiver ? 2 : 1,
            'method' => $this->clientNumber() !== null ? 1 : 2,
            'clientNumber' => $this->clientNumber(),
            'deliveryType' => $this->deliveryType($request),
            'parcelsCount' => count($request->parcels),
            'cashOnDelivery' => $request->hasCod() ? Money::fromCents((int) $request->codAmountCents) : null,
            'insurance' => $request->hasDeclaredValue() ? Money::fromCents((int) $request->declaredValueCents) : null,
        ] + $this->size($request, 'sizeL', 'sizeW', 'sizeH'));

        return $this->mapPrice(self::assoc($this->call('calculateprice', self::assoc(array_replace_recursive($payload, $request->options)))), $request->serviceCode);
    }

    public function createShipment(ShipmentRequest $request): Shipment
    {
        $payload = self::assoc(array_replace_recursive($this->waybill($request), $request->options));
        $data = $this->withoutRetries(fn (): mixed => $this->call('createshipment', $payload));

        // The standard answer is ["barcode"], the extended answer is an object.
        $row = is_array($data) && array_is_list($data) ? ['barcode' => $data[0] ?? null] : self::assoc($data);
        $barcode = self::str($row['barcode'] ?? null)
            ?? throw new ValidationFailed($this->name(), 'Evropat did not return a waybill number.');

        return new Shipment(
            courier: $this->name(),
            trackingNumber: $barcode,
            parcelIds: [$barcode],
            price: isset($row['priceTotal']) ? new Quote($this->name(), Money::toCents(self::float($row['priceTotal'])), $this->currency(), raw: $row) : null,
            raw: $row,
        );
    }

    public function label(string $trackingNumber, ?PaperSize $size = null): Label
    {
        return $this->labels([$trackingNumber], $size)[0];
    }

    /** One PDF for up to 200 waybills. */
    public function labels(array $trackingNumbers, ?PaperSize $size = null): array
    {
        if ($trackingNumbers === []) {
            return [];
        }

        $labels = [];

        foreach (array_chunk($trackingNumbers, 200) as $chunk) {
            $response = $this->send(fn (PendingRequest $http): Response => $http
                ->accept('application/pdf, application/json')
                ->get('print', [
                    'clientKey' => $this->requireConfig('api_key'),
                    'barcodes' => json_encode($chunk),
                    'format' => $this->paperSize($size, PaperSize::A4)->value,
                ]));

            if (! str_starts_with($response->body(), '%PDF')) {
                $this->handle($response);

                throw new ValidationFailed($this->name(), 'Evropat did not return a PDF label.');
            }

            $labels[] = new Label($this->name(), $chunk[0], $response->body(), trackingNumbers: count($chunk) > 1 ? $chunk : []);
        }

        return $labels;
    }

    public function track(string $trackingNumber): array
    {
        $events = array_map(fn (array $row): TrackingEvent => new TrackingEvent(
            courier: $this->name(),
            status: self::statusFromText(self::str($row['stateName'] ?? null)),
            description: trim(self::str($row['stateName'] ?? null).' '.self::str($row['additionalInformation'] ?? null)),
            occurredAt: is_string($row['dateAndTime'] ?? null) ? CarbonImmutable::parse($row['dateAndTime'], 'Europe/Sofia') : null,
            code: self::str($row['stateName'] ?? null),
            raw: $row,
        ), self::rows($this->call('getshipmenthistory', ['shipmentBarCode' => $trackingNumber])));

        return self::oldestFirst($events);
    }

    /** Only waybills in status "Created" or "Printed" can be cancelled. */
    public function cancel(string $trackingNumber): void
    {
        if ($this->withoutRetries(fn (): mixed => $this->call('cancelshipment', ['shipmentBarcode' => $trackingNumber])) !== true) {
            throw new ValidationFailed($this->name(), 'Evropat did not cancel the waybill.');
        }
    }

    /**
     * A courier request takes the first waybill as its template (address, office); later waybills
     * with the same data are added to it by Evropat.
     */
    public function requestPickup(PickupRequest $request): Pickup
    {
        $payload = self::assoc(array_replace_recursive(self::filled([
            'pickupDate' => $request->date->format('Y-m-d'),
            'pickupTimeFrom' => $request->readyFrom,
            'pickupTimeTo' => $request->readyUntil,
            'shipmentBarcode' => $request->trackingNumbers[0] ?? null,
            'personName' => $request->contact?->name,
            'phone' => $request->contact !== null ? Phone::international($request->contact->phone) : null,
        ]), $request->options));

        $id = self::str($this->withoutRetries(fn (): mixed => $this->call('createcourierrequest', $payload)))
            ?? throw new ValidationFailed($this->name(), 'Evropat did not return a courier request id.');

        return new Pickup($this->name(), $id, $request->trackingNumbers, $request->from(), $request->until());
    }

    /**
     * Raw call to any Evropat method. The API key is added for you.
     *
     * @param  array<string, mixed>  $payload
     */
    public function call(string $method, array $payload = [], ?int $timeout = null): mixed
    {
        return $this->handle($this->send(
            fn (PendingRequest $http): Response => $http->asJson()->post($method, ['clientKey' => $this->requireConfig('api_key')] + $payload),
            $timeout,
        ));
    }

    /**
     * Unwraps {error, errorMessage, response}. The error code names the field, for example
     * INVALID_RECIPIENT_PHONE becomes "recipientPhone".
     */
    private function handle(Response $response): mixed
    {
        $this->throwForTransport($response);

        $json = self::assoc($this->decode($response));
        $code = self::str($json['error'] ?? null);

        if ($code === null && ! $response->successful()) {
            throw new ValidationFailed($this->name(), 'Evropat rejected the request (HTTP '.$response->status().').', status: $response->status());
        }

        if ($code === null) {
            return $json['response'] ?? null;
        }

        $message = self::str($json['errorMessage'] ?? null) ?? $code;

        if ($code === 'INVALID_CLIENT_KEY') {
            throw new AuthenticationFailed($this->name(), 'Evropat rejected the API key.', $response->status(), $code);
        }

        $field = Str::camel(strtolower((string) preg_replace('/^INVALID_/', '', $code)));

        throw new ValidationFailed($this->name(), $message, [$field => $message], $response->status(), $code);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapOffice(array $row): Office
    {
        $from = self::str($row['officeWorkTimeFrom'] ?? null);
        $to = self::str($row['officeWorkTimeTo'] ?? null);

        return new Office(
            courier: $this->name(),
            id: (string) self::str($row['officeID'] ?? null),
            type: OfficeType::Office,
            name: (string) self::str($row['officeName'] ?? null),
            cityId: self::str($row['officeDestinationID'] ?? null),
            address: self::str($row['officeAddress'] ?? null),
            latitude: self::float($row['lat'] ?? null),
            longitude: self::float($row['lng'] ?? null),
            workingHours: self::weekHours($from !== null && $to !== null ? $from.'-'.$to : null),
            raw: $row,
        );
    }

    /**
     * Picks the price in the package currency (EUR) from the main or second currency of the answer.
     *
     * @param  array<string, mixed>  $data
     */
    private function mapPrice(array $data, ?string $serviceCode): Quote
    {
        $euro = fn (mixed $currency): bool => in_array(strtoupper((string) self::str($currency)), ['EUR', 'EURO'], true);
        [$price, $currency] = match (true) {
            $euro($data['mainCurrency'] ?? 'EUR') => [$data['price'] ?? null, 'EUR'],
            $euro($data['secondCurrency'] ?? null) => [$data['priceSecondCurrency'] ?? null, 'EUR'],
            default => [$data['price'] ?? null, (string) self::str($data['mainCurrency'] ?? null)],
        };

        // The service prices are only in the main currency, so they are used only when that is EUR.
        $line = fn (string $key): ?PriceLine => $euro($data['mainCurrency'] ?? 'EUR') && self::float($data[$key] ?? null) !== null
            ? new PriceLine(Money::toCents(self::float($data[$key])))
            : null;

        return new Quote(
            courier: $this->name(),
            priceCents: Money::toCents(self::float($price) ?? 0),
            currency: $currency,
            serviceCode: $serviceCode,
            raw: $data,
            delivery: $line('mainServicePrice'),
            codFee: $line('cashOnDeliveryPrice'),
            insuranceFee: $line('insurancePrice'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function waybill(ShipmentRequest $request): array
    {
        $sender = $request->sender;
        $receiver = $request->receiver;
        $fileId = self::str($this->config('sender_file_id'));
        $clientNumber = $this->clientNumber();

        $payload = [
            'senderFileID' => $fileId !== null ? (int) $fileId : null,
            'senderDestID' => $fileId === null || $sender->toOffice() ? $this->destinationOf($sender, 'sender') : null,
            'senderOfficeID' => $sender->toOffice() ? (int) $sender->officeId : null,
            // Required even for an office sender; Evropat replaces it with the office address then.
            'senderAddress' => $fileId === null ? ($sender->address?->line() ?: 'офис '.$sender->officeId) : null,
            'senderAddressNumber' => $sender->address?->streetNo,
            'senderName' => $fileId === null ? $sender->name : null,
            'senderFirm' => $sender->companyName,
            'senderPhone' => $fileId === null ? Phone::international($sender->phone) : null,
            'recipientDestID' => $this->destinationOf($receiver, 'receiver'),
            'recipientOfficeID' => $receiver->toOffice() ? (int) $receiver->officeId : null,
            'recipientName' => $receiver->name,
            'recipientFirm' => $receiver->companyName,
            'recipientPhone' => Phone::international($receiver->phone),
            'recipientEmail' => $receiver->email,
            'deliveryType' => $this->deliveryType($request),
            'shipmentType' => self::SHIPMENT_TYPE_PARCELS,
            'paymentWay' => ($request->payer === Payer::Receiver ? 2 : 1) + ($clientNumber !== null ? 2 : 0),
            'clientNumber' => $clientNumber,
            'shipmentDescription' => $request->contents,
            'parcelCount' => count($request->parcels),
            'shipmentWeight' => max(self::MIN_WEIGHT_KG, $request->totalWeightKg()),
            'cashOnDelivery' => $request->hasCod() ? Money::fromCents((int) $request->codAmountCents) : null,
            'shipmentValue' => $request->hasDeclaredValue() ? Money::fromCents((int) $request->declaredValueCents) : null,
            'notification' => $receiver->email !== null ? true : null,
            'shipmentMoreInfo' => $request->reference,
            'extendedResponse' => true,
        ] + $this->size($request, 'length', 'width', 'height');

        if (! $receiver->toOffice() && $receiver->address !== null) {
            $address = $receiver->address;
            $payload += [
                'recipientAddressID' => $address->streetId ?? $address->quarterId,
                'recipientAddress' => $address->street ?? $address->quarter ?? $address->line(),
                'recipientAddressNumber' => $address->streetNo,
                'recipientBuildingNumber' => $address->block,
                'recipientEntranceNumber' => $address->entrance,
                'recipientFloorNumber' => $address->floor,
                'recipientApartmentNumber' => $address->apartment,
                'recipientAddressAddition' => $address->note,
            ];
        } else {
            // Evropat replaces it with the office address; it is still a required field.
            $payload['recipientAddress'] = 'офис '.$receiver->officeId;
        }

        return self::filled($payload);
    }

    /** 1 office to office, 2 office to door, 3 door to office, 4 door to door. */
    private function deliveryType(ShipmentRequest $request): int
    {
        return match ([$request->sender->toOffice(), $request->receiver->toOffice()]) {
            [true, true] => 1,
            [true, false] => 2,
            [false, true] => 3,
            default => 4,
        };
    }

    /**
     * Evropat needs destination (city) ids. Offices are looked up in the cached office list.
     */
    private function destinationOf(Party $party, string $side): int
    {
        if ($party->address?->cityId !== null) {
            return (int) $party->address->cityId;
        }

        foreach ($party->toOffice() ? $this->offices() : [] as $office) {
            if ($office->id === $party->officeId && $office->cityId !== null) {
                return (int) $office->cityId;
            }
        }

        if ($side === 'sender' && ($id = self::str($this->config('sender_destination_id'))) !== null) {
            return (int) $id;
        }

        throw new ValidationFailed($this->name(), "Evropat needs the {$side} city id (destination) or a known office.", [$side.'DestID' => 'required']);
    }

    /**
     * Size of a single parcel, in the field names of the method.
     *
     * @return array<string, int|null>
     */
    private function size(ShipmentRequest $request, string $length, string $width, string $height): array
    {
        $parcel = $request->parcels[0];

        if (count($request->parcels) !== 1 || ! $parcel->lengthCm || ! $parcel->widthCm || ! $parcel->heightCm) {
            return [];
        }

        return [$length => $parcel->lengthCm, $width => $parcel->widthCm, $height => $parcel->heightCm];
    }

    private function clientNumber(): ?string
    {
        return self::str($this->config('client_number'));
    }
}
