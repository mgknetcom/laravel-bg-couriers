<?php

namespace Mgknetcom\BgCouriers\Enums;

enum Capability: string
{
    case Cities = 'cities';
    case Offices = 'offices';
    case Lockers = 'lockers';
    case Quote = 'quote';
    case CreateShipment = 'create_shipment';
    case Label = 'label';
    case Tracking = 'tracking';
    case Cancel = 'cancel';
}
