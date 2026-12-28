<?php

declare(strict_types=1);

namespace Mgknetcom\BgCouriers\Enums;

enum Payer: string
{
    case Sender = 'sender';
    case Receiver = 'receiver';
}
