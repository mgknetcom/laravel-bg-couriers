<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Default courier
    |--------------------------------------------------------------------------
    |
    | The driver used by BgCouriers::driver() when no name is given.
    | Supported: "econt", "speedy", "boxnow", "sameday", "fake".
    |
    */

    'default' => env('BG_COURIERS_DEFAULT', 'econt'),

    /*
    |--------------------------------------------------------------------------
    | HTTP settings shared by all drivers
    |--------------------------------------------------------------------------
    |
    | Timeouts are in seconds. Retries only happen on connection errors and
    | 5xx answers, never on validation errors. "retry_sleep" is milliseconds.
    |
    */

    'http' => [
        'timeout' => (int) env('BG_COURIERS_TIMEOUT', 20),
        // Whole-country lists (all Econt cities, all offices) are large and slow.
        'list_timeout' => (int) env('BG_COURIERS_LIST_TIMEOUT', 120),
        'connect_timeout' => (int) env('BG_COURIERS_CONNECT_TIMEOUT', 5),
        'retries' => (int) env('BG_COURIERS_RETRIES', 2),
        'retry_sleep' => (int) env('BG_COURIERS_RETRY_SLEEP', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache for slow lists
    |--------------------------------------------------------------------------
    |
    | Offices, lockers and city lists change rarely and some couriers answer
    | slowly, so they are cached. TTL is in seconds. Set "store" to null to
    | use the default cache store.
    |
    */

    'cache' => [
        'enabled' => (bool) env('BG_COURIERS_CACHE', true),
        'store' => env('BG_COURIERS_CACHE_STORE'),
        'prefix' => 'bg-couriers',
        'ttl' => (int) env('BG_COURIERS_CACHE_TTL', 60 * 60 * 24),
    ],

    'currency' => 'EUR',

    'couriers' => [

        'econt' => [
            'sandbox' => (bool) env('ECONT_SANDBOX', true),
            'username' => env('ECONT_USERNAME'),
            'password' => env('ECONT_PASSWORD'),
            'base_url' => [
                'sandbox' => 'https://demo.econt.com/ee/services',
                'live' => 'https://ee.econt.com/services',
            ],
            // "cash" or "credit" (credit needs a contract with Econt).
            'sender_payment_method' => env('ECONT_SENDER_PAYMENT_METHOD', 'cash'),
            'shipment_type' => 'pack',
            // Your cash on delivery pay-out agreement code (cdPayOptionsTemplate), when you have one.
            'cd_agreement' => env('ECONT_CD_AGREEMENT'),
        ],

        'speedy' => [
            // Speedy has one host. Test accounts are separate users on it.
            'username' => env('SPEEDY_USERNAME'),
            'password' => env('SPEEDY_PASSWORD'),
            'client_system_id' => env('SPEEDY_CLIENT_SYSTEM_ID'),
            // When set, the sender is this client object of your contract.
            'client_id' => env('SPEEDY_CLIENT_ID'),
            'language' => env('SPEEDY_LANGUAGE', 'BG'),
            'base_url' => env('SPEEDY_BASE_URL', 'https://api.speedy.bg/v1'),
            'country_id' => 100,
            // 505 is "Standard 24 hours". Check /services for your contract.
            'service_id' => (int) env('SPEEDY_SERVICE_ID', 505),
            'package' => 'BOX',
            'paper_size' => env('SPEEDY_PAPER_SIZE', 'A6'),
        ],

        'boxnow' => [
            'sandbox' => (bool) env('BOXNOW_SANDBOX', true),
            'client_id' => env('BOXNOW_CLIENT_ID'),
            'client_secret' => env('BOXNOW_CLIENT_SECRET'),
            // BOX NOW sends the exact API URL together with the credentials.
            // These defaults are the Bulgarian hosts; override if yours differ.
            'base_url' => [
                'sandbox' => env('BOXNOW_SANDBOX_URL', 'https://api-stage.boxnow.bg'),
                'live' => env('BOXNOW_LIVE_URL', 'https://api-production.boxnow.bg'),
            ],
            // Your warehouse location id from /api/v1/origins, or "any-apm".
            'origin_location_id' => env('BOXNOW_ORIGIN_LOCATION_ID'),
            'allow_return' => true,
            // Needed only when your account manages several partners.
            'partner_id' => env('BOXNOW_PARTNER_ID'),
        ],

        'sameday' => [
            'sandbox' => (bool) env('SAMEDAY_SANDBOX', true),
            'username' => env('SAMEDAY_USERNAME'),
            'password' => env('SAMEDAY_PASSWORD'),
            'base_url' => [
                'sandbox' => 'https://sameday-api-bg.demo.zitec.com',
                'live' => 'https://api.sameday.bg',
            ],
            // Ids from /api/client/pickup-points and /api/client/services.
            'pickup_point_id' => env('SAMEDAY_PICKUP_POINT_ID'),
            'contact_person_id' => env('SAMEDAY_CONTACT_PERSON_ID'),
            'service_id' => env('SAMEDAY_SERVICE_ID'),
            'locker_service_id' => env('SAMEDAY_LOCKER_SERVICE_ID'),
            'pudo_service_id' => env('SAMEDAY_PUDO_SERVICE_ID'),
            'paper_size' => env('SAMEDAY_PAPER_SIZE', 'A6'),
        ],

        'expressone' => [
            // Express One has one host; the REST account is separate from the my.expressone.bg login.
            'username' => env('EXPRESSONE_USERNAME'),
            'password' => env('EXPRESSONE_PASSWORD'),
            'base_url' => env('EXPRESSONE_BASE_URL', 'https://system.expressone.bg/api/web/1'),
            'country_id' => 100,
            // Optional: the id of your sending address from list-object, when you have several.
            'sender_object_id' => env('EXPRESSONE_SENDER_OBJECT_ID'),
            // A4, A6 or empty for the label setting of your account.
            'paper_size' => env('EXPRESSONE_PAPER_SIZE'),
        ],

        'evropat' => [
            // The API key is generated in online.evropat.com (Settings), after Evropat sales enable it.
            'api_key' => env('EVROPAT_API_KEY'),
            'base_url' => env('EVROPAT_BASE_URL', 'https://api.evropat.com'),
            // Your contract number: prices and payment by invoice. Empty = cash prices.
            'client_number' => env('EVROPAT_CLIENT_NUMBER'),
            // Optional: a sender from your client library (getclientaddresses).
            'sender_file_id' => env('EVROPAT_SENDER_FILE_ID'),
            // Fallback sender city when the sender has neither an office nor an address city id.
            'sender_destination_id' => env('EVROPAT_SENDER_DESTINATION_ID'),
            'paper_size' => env('EVROPAT_PAPER_SIZE', 'A4'),
        ],

        'fake' => [],
    ],
];
