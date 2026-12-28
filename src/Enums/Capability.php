<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

/**
 * Operations a courier driver can do. Check with Courier::supports().
 */
enum Capability: string
{
    case Cities = 'cities';
    case Streets = 'streets';
    case Offices = 'offices';
    case Lockers = 'lockers';
    case Quote = 'quote';
    case CreateShipment = 'create_shipment';
    case Label = 'label';
    case Tracking = 'tracking';
    case Cancel = 'cancel';
    case Pickup = 'pickup';
}
