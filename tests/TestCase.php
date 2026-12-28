<?php

namespace Mgknetcom\BgCouriers\Tests;

use Illuminate\Support\Facades\Http;
use Mgknetcom\BgCouriers\BgCouriersServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test may reach a real courier unless it opts in (see tests/Integration).
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [BgCouriersServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('bg-couriers.http.retry_sleep', 0);
        $app['config']->set('bg-couriers.couriers.econt.username', 'econt-user');
        $app['config']->set('bg-couriers.couriers.econt.password', 'econt-secret');
        $app['config']->set('bg-couriers.couriers.speedy.username', 'speedy-user');
        $app['config']->set('bg-couriers.couriers.speedy.password', 'speedy-secret');
        $app['config']->set('bg-couriers.couriers.boxnow.client_id', 'boxnow-client');
        $app['config']->set('bg-couriers.couriers.boxnow.client_secret', 'boxnow-secret');
        $app['config']->set('bg-couriers.couriers.boxnow.origin_location_id', '2');
        $app['config']->set('bg-couriers.couriers.sameday.username', 'sameday-user');
        $app['config']->set('bg-couriers.couriers.sameday.password', 'sameday-secret');
        $app['config']->set('bg-couriers.couriers.sameday.pickup_point_id', '11');
        $app['config']->set('bg-couriers.couriers.sameday.contact_person_id', '22');
        $app['config']->set('bg-couriers.couriers.sameday.service_id', '7');
        $app['config']->set('bg-couriers.couriers.sameday.locker_service_id', '15');
        $app['config']->set('bg-couriers.couriers.sameday.pudo_service_id', '16');
    }
}
