<?php

use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Drivers\AbstractDriver;
use Mgknetcom\BgCouriers\Exceptions\CourierException;

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r', 'var_export', 'die', 'exit', 'error_log'])
    ->not->toBeUsed();

arch('every file declares strict types')
    ->expect('Mgknetcom\BgCouriers')
    ->toUseStrictTypes();

arch('data objects are final and readonly')
    ->expect('Mgknetcom\BgCouriers\Data')
    ->toBeFinal()
    ->toBeReadonly();

arch('enums are enums')
    ->expect('Mgknetcom\BgCouriers\Enums')
    ->toBeEnums();

arch('HTTP goes through the Laravel client, never Guzzle or curl directly')
    ->expect('Mgknetcom\BgCouriers')
    ->not->toUse(['GuzzleHttp', 'curl_init', 'curl_exec', 'file_get_contents', 'fsockopen']);

arch('the package does not log by itself')
    ->expect('Mgknetcom\BgCouriers')
    ->not->toUse(['Illuminate\Support\Facades\Log', 'Psr\Log\LoggerInterface']);

arch('every courier driver extends the base driver')
    ->expect(['Mgknetcom\BgCouriers\Drivers\Econt', 'Mgknetcom\BgCouriers\Drivers\Speedy', 'Mgknetcom\BgCouriers\Drivers\BoxNow', 'Mgknetcom\BgCouriers\Drivers\Sameday', 'Mgknetcom\BgCouriers\Drivers\ExpressOne', 'Mgknetcom\BgCouriers\Drivers\Evropat'])
    ->classes()
    ->toExtend(AbstractDriver::class)
    ->toHaveSuffix('Driver');

arch('every driver implements the courier contract')
    ->expect('Mgknetcom\BgCouriers\Drivers')
    ->classes()
    ->toImplement(Courier::class);

arch('every exception extends the package base exception')
    ->expect('Mgknetcom\BgCouriers\Exceptions')
    ->classes()
    ->toExtend(CourierException::class)
    ->ignoring(CourierException::class);

arch('drivers are only used through the manager and the contract')
    ->expect('Mgknetcom\BgCouriers\Drivers')
    ->toOnlyBeUsedIn(['Mgknetcom\BgCouriers\Drivers', 'Mgknetcom\BgCouriers\BgCouriersManager', 'Mgknetcom\BgCouriers\Facades']);
