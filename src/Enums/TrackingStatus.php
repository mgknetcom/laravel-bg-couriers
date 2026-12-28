<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

/**
 * Normalised tracking status. The courier's own code stays in TrackingEvent::$code.
 */
enum TrackingStatus: string
{
    case Created = 'created';
    case InTransit = 'in_transit';
    case AtOffice = 'at_office';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case FailedAttempt = 'failed_attempt';
    case Refused = 'refused';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Cancelled], true);
    }
}
