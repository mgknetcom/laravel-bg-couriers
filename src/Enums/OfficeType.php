<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

enum OfficeType: string
{
    /** A staffed office or partner point (PUDO). */
    case Office = 'office';

    /** An automated parcel locker (Econtomat, Speedy APT, BOX NOW, easybox). */
    case Locker = 'locker';
}
