<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Mgknetcom\BgCouriers\Console\SyncCommand;
use Mgknetcom\BgCouriers\Contracts\Courier;

class BgCouriersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bg-couriers.php', 'bg-couriers');

        $this->app->singleton(BgCouriersManager::class, fn (Container $app): BgCouriersManager => new BgCouriersManager($app));
        $this->app->alias(BgCouriersManager::class, 'bg-couriers');

        $this->app->bind(Courier::class, fn (Container $app): Courier => $app->make(BgCouriersManager::class)->driver());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class]);

            $this->publishes([
                __DIR__.'/../config/bg-couriers.php' => $this->app->configPath('bg-couriers.php'),
            ], 'bg-couriers-config');
        }
    }

    /**
     * @return list<string>
     */
    public function provides(): array
    {
        return [BgCouriersManager::class, 'bg-couriers', Courier::class];
    }
}
