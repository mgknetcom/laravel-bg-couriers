<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Console;

use Illuminate\Console\Command;
use Mgknetcom\BgCouriers\BgCouriersManager;
use Mgknetcom\BgCouriers\Contracts\SyncsLists;
use Mgknetcom\BgCouriers\Exceptions\CourierException;
use Mgknetcom\BgCouriers\Exceptions\MissingConfiguration;

/**
 * Reloads cities, offices and lockers into the cache, so checkout never waits for a slow list.
 * Schedule it, for example daily: Schedule::command('bg-couriers:sync')->dailyAt('04:00');
 */
class SyncCommand extends Command
{
    protected $signature = 'bg-couriers:sync {driver?* : Drivers to sync (default: every configured one)}';

    protected $description = 'Reload courier cities, offices and lockers into the cache';

    public function handle(BgCouriersManager $manager): int
    {
        /** @var list<string> $asked */
        $asked = (array) $this->argument('driver');
        $names = $asked !== [] ? $asked : array_values(array_diff($manager->available(), ['fake']));
        $failed = false;

        foreach ($names as $name) {
            try {
                $driver = $manager->driver($name);

                if (! $driver instanceof SyncsLists) {
                    $this->line("{$name}: nothing to sync");

                    continue;
                }

                $counts = $driver->sync();
                $summary = implode(', ', array_map(fn (string $list, int $count): string => "{$count} {$list}", array_keys($counts), $counts));
                $this->info("{$name}: ".($summary !== '' ? $summary : 'nothing to sync'));
            } catch (MissingConfiguration $e) {
                // Not set up in this app: only an error when it was asked for by name.
                if ($asked !== []) {
                    $this->error($e->getMessage());
                    $failed = true;
                } else {
                    $this->line("{$name}: skipped, not configured");
                }
            } catch (CourierException $e) {
                $this->error($e->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
