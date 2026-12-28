<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Contracts;

/**
 * A driver whose slow lists (cities, offices, lockers) can be reloaded into the cache ahead of time.
 */
interface SyncsLists
{
    /**
     * Reloads every cached list from the courier.
     *
     * @return array<string, int> number of entries per list, e.g. ['offices' => 120]
     */
    public function sync(): array;
}
