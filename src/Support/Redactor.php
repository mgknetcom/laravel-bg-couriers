<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Support;

/**
 * Removes personal data and secrets before text reaches an exception or a log.
 */
final class Redactor
{
    /** Keys whose values are always hidden in arrays. */
    private const SECRET_KEYS = [
        'password', 'userName', 'username', 'client_secret', 'client_id', 'access_token',
        'token', 'authorization', 'x-auth-password', 'x-auth-username', 'x-auth-token',
        'clientKey', 'api_key', 'x-access-token', 'authorization_code',
    ];

    /** Keys that carry personal data. */
    private const PERSONAL_KEYS = [
        'phone', 'phones', 'phone1', 'phone2', 'phone3', 'phoneNumber', 'contactNumber', 'number',
        'email', 'emails', 'contactEmail', 'name', 'clientName', 'contactName', 'personalIDNumber',
        'molEGN', 'receiverIBAN', 'iban', 'address', 'fullAddress', 'street', 'num', 'streetNo',
        'streetName', 'addressLine1', 'addressLine2', 'addressNote', 'other', 'notifySMSOnAccepted',
        'notifyOnAccepted',
    ];

    public static function text(string $text): string
    {
        // Emails.
        $text = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[email]', $text);

        // Phone numbers: 7 or more digits, optional leading + and spaces or dashes inside.
        return (string) preg_replace_callback(
            '/\+?\d[\d \-]{5,}\d/',
            function (array $match): string {
                $digits = preg_replace('/\D/', '', $match[0]) ?? '';

                return strlen($digits) >= 7 ? self::phone($digits) : $match[0];
            },
            $text,
        );
    }

    /**
     * Keeps the last 3 digits so support can still match a number.
     */
    public static function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return $digits === '' ? '' : '***'.substr($digits, -3);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function array(array $data): array
    {
        $secret = array_map('strtolower', self::SECRET_KEYS);
        $personal = array_map('strtolower', self::PERSONAL_KEYS);

        foreach ($data as $key => $value) {
            $lower = is_string($key) ? strtolower($key) : null;

            if ($lower !== null && in_array($lower, $secret, true)) {
                $data[$key] = '[secret]';
            } elseif ($lower !== null && in_array($lower, $personal, true) && $value !== null && ! is_bool($value)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = self::array($value);
            } elseif (is_string($value)) {
                $data[$key] = self::text($value);
            }
        }

        return $data;
    }
}
