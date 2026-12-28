<?php

use Mgknetcom\BgCouriers\Support\Money;
use Mgknetcom\BgCouriers\Support\Phone;
use Mgknetcom\BgCouriers\Support\Redactor;

it('converts money without float drift', function () {
    expect(Money::toCents(4.21))->toBe(421)
        ->and(Money::toCents('19.99'))->toBe(1999)
        ->and(Money::toCents(0.1 + 0.2))->toBe(30)
        ->and(Money::toCents(null))->toBe(0)
        ->and(Money::fromCents(2550))->toBe(25.5)
        ->and(Money::format(5))->toBe('0.05')
        ->and(Money::format(123456))->toBe('1234.56');
});

it('normalises Bulgarian phone numbers', function () {
    expect(Phone::international('0888 123 456'))->toBe('+359888123456')
        ->and(Phone::international('00359888123456'))->toBe('+359888123456')
        ->and(Phone::international('359888123456'))->toBe('+359888123456')
        ->and(Phone::international('+40 722 123 456'))->toBe('+40722123456')
        ->and(Phone::clean('(0888) 123-456'))->toBe('0888123456');
});

it('hides phones and emails in text', function () {
    $text = Redactor::text('Call +359 888 123 456 or 0888-123-457, write to ivan.petrov@example.test. Order 12345.');

    expect($text)->toBe('Call ***456 or ***457, write to [email]. Order 12345.');
});

it('hides secrets and personal data in arrays', function () {
    $clean = Redactor::array([
        'userName' => 'shop',
        'password' => 'secret',
        'label' => [
            'receiverClient' => ['name' => 'Иван Петров', 'phones' => ['0888123456']],
            'weight' => 1.5,
            'shipmentDescription' => 'Call 0888123456',
            'keepUpright' => true,
        ],
    ]);

    expect($clean)->toBe([
        'userName' => '[secret]',
        'password' => '[secret]',
        'label' => [
            'receiverClient' => ['name' => '[redacted]', 'phones' => '[redacted]'],
            'weight' => 1.5,
            'shipmentDescription' => 'Call ***456',
            'keepUpright' => true,
        ],
    ]);
});
