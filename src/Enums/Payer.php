<?php

namespace Mgknetcom\BgCouriers\Enums;

enum Payer: string
{
    case Sender = 'sender';
    case Receiver = 'receiver';
}
