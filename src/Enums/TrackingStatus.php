<?php

namespace Mgknetcom\BgCouriers\Enums;

/**
 * A small common set of statuses. Each driver maps its own codes to these;
 * the original courier status is always kept in TrackingEvent::$code.
 */
enum TrackingStatus: string
{
    case Created = 'created';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case ReadyForPickup = 'ready_for_pickup';
    case Delivered = 'delivered';
    case FailedAttempt = 'failed_attempt';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled], true);
    }
}
