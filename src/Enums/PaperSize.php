<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

/**
 * Label paper size. Couriers that print one fixed size ignore it.
 */
enum PaperSize: string
{
    case A4 = 'A4';
    case A6 = 'A6';
}
