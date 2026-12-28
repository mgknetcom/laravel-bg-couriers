<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

/**
 * Where a courier can deliver.
 */
enum Destination: string
{
    case Office = 'office';
    case Address = 'address';
    case Locker = 'locker';
}
