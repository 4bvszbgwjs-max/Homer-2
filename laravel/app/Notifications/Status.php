<?php

declare(strict_types=1);

namespace App\Notifications;

enum Status: int
{
    case New = 0;
    case Ready = 1;
    case Sending = 2;
    case Sent = 3;
    case Unsent = 4;
    case Undelivered = 5;
    case Expired = 6;
    case Delivered = 7;
    case Read = 8;
}
