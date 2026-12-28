<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Data;

use InvalidArgumentException;
use Mgknetcom\BgCouriers\Enums\OfficeType;

/**
 * Sender or receiver. Give either an address (door delivery) or an
 * officeId (office or locker of the same courier).
 */
final readonly class Party
{
    public function __construct(
        public string $name,
        public string $phone,
        public ?string $email = null,
        public ?Address $address = null,
        public ?string $officeId = null,
        public OfficeType $officeType = OfficeType::Office,
        public ?string $companyName = null,
    ) {
        if (trim($name) === '' || trim($phone) === '') {
            throw new InvalidArgumentException('A party needs a name and a phone number.');
        }

        if ($address === null && ($officeId === null || $officeId === '')) {
            throw new InvalidArgumentException('A party needs an address or an officeId.');
        }
    }

    public static function atOffice(string $name, string $phone, string $officeId, ?string $email = null): self
    {
        return new self($name, $phone, $email, officeId: $officeId);
    }

    public static function atLocker(string $name, string $phone, string $lockerId, ?string $email = null): self
    {
        return new self($name, $phone, $email, officeId: $lockerId, officeType: OfficeType::Locker);
    }

    public static function atAddress(string $name, string $phone, Address $address, ?string $email = null): self
    {
        return new self($name, $phone, $email, address: $address);
    }

    public function toOffice(): bool
    {
        return $this->officeId !== null && $this->officeId !== '';
    }
}
