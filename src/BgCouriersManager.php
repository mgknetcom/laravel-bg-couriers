<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Manager;
use InvalidArgumentException;
use Mgknetcom\BgCouriers\Contracts\Courier;
use Mgknetcom\BgCouriers\Drivers\BoxNow\BoxNowDriver;
use Mgknetcom\BgCouriers\Drivers\Econt\EcontDriver;
use Mgknetcom\BgCouriers\Drivers\Evropat\EvropatDriver;
use Mgknetcom\BgCouriers\Drivers\ExpressOne\ExpressOneDriver;
use Mgknetcom\BgCouriers\Drivers\Fake\FakeCourier;
use Mgknetcom\BgCouriers\Drivers\Sameday\SamedayDriver;
use Mgknetcom\BgCouriers\Drivers\Speedy\SpeedyDriver;

/**
 * BgCouriers::driver('econt')->offices(). Works like Laravel's own managers,
 * so extend() can add a courier from your app.
 */
class BgCouriersManager extends Manager
{
    private ?FakeCourier $fake = null;

    public function getDefaultDriver(): string
    {
        $default = $this->config->get('bg-couriers.default', 'econt');

        return is_string($default) ? $default : 'econt';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): Courier
    {
        if ($this->fake !== null) {
            return $this->fake->as($driver ?? $this->getDefaultDriver());
        }

        $courier = parent::driver($driver);

        if (! $courier instanceof Courier) {
            throw new InvalidArgumentException('Courier drivers must implement '.Courier::class.'.');
        }

        return $courier;
    }

    public function courier(?string $name = null): Courier
    {
        return $this->driver($name);
    }

    /**
     * Every driver returns the same in-memory fake. Use it in your app tests.
     */
    public function fake(?FakeCourier $fake = null): FakeCourier
    {
        return $this->fake = $fake ?? new FakeCourier;
    }

    public function isFaking(): bool
    {
        return $this->fake !== null;
    }

    /**
     * @return list<string>
     */
    public function available(): array
    {
        $couriers = $this->config->get('bg-couriers.couriers', []);

        return is_array($couriers) ? array_map('strval', array_keys($couriers)) : [];
    }

    protected function createEcontDriver(): EcontDriver
    {
        return new EcontDriver(...$this->dependencies('econt'));
    }

    protected function createSpeedyDriver(): SpeedyDriver
    {
        return new SpeedyDriver(...$this->dependencies('speedy'));
    }

    protected function createBoxnowDriver(): BoxNowDriver
    {
        return new BoxNowDriver(...$this->dependencies('boxnow'));
    }

    protected function createEvropatDriver(): EvropatDriver
    {
        return new EvropatDriver(...$this->dependencies('evropat'));
    }

    protected function createExpressoneDriver(): ExpressOneDriver
    {
        return new ExpressOneDriver(...$this->dependencies('expressone'));
    }

    protected function createSamedayDriver(): SamedayDriver
    {
        return new SamedayDriver(...$this->dependencies('sameday'));
    }

    protected function createFakeDriver(): FakeCourier
    {
        return new FakeCourier;
    }

    /**
     * @return array{0: HttpFactory, 1: CacheFactory, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    private function dependencies(string $name): array
    {
        /** @var array<string, mixed> $settings */
        $settings = (array) $this->config->get('bg-couriers', []);
        /** @var array<string, mixed> $config */
        $config = (array) $this->config->get('bg-couriers.couriers.'.$name, []);

        return [
            $this->container->make(HttpFactory::class),
            $this->container->make(CacheFactory::class),
            $config,
            $settings,
        ];
    }
}
