<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Facades;

use Illuminate\Support\Facades\Facade;
use Mgknetcom\BgCouriers\BgCouriersManager;
use Mgknetcom\BgCouriers\Drivers\Fake\FakeCourier;

/**
 * @method static \Mgknetcom\BgCouriers\Contracts\Courier driver(string|null $driver = null)
 * @method static \Mgknetcom\BgCouriers\Contracts\Courier courier(string|null $name = null)
 * @method static bool isFaking()
 * @method static list<string> available()
 * @method static BgCouriersManager extend(string $driver, \Closure $callback)
 * @method static string getDefaultDriver()
 *
 * @see BgCouriersManager
 */
class BgCouriers extends Facade
{
    public static function fake(?FakeCourier $fake = null): FakeCourier
    {
        /** @var BgCouriersManager $manager */
        $manager = static::getFacadeRoot();

        return $manager->fake($fake);
    }

    protected static function getFacadeAccessor(): string
    {
        return BgCouriersManager::class;
    }
}
