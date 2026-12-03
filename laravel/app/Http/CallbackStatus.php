<?php

declare(strict_types=1);

namespace App\Http;

use App\Notifications\Status;

final class CallbackStatus
{
    /**
     * Provider callbacks are a legacy contract. The "sending" alias is kept
     * for backwards compatibility and intentionally maps to sent (3).
     */
    private const MAP = [
        'sent' => Status::Sent->value,
        'sending' => Status::Sent->value,
        'unsent' => Status::Unsent->value,
        'undelivered' => Status::Undelivered->value,
        'delivered' => Status::Delivered->value,
        'read' => Status::Read->value,
    ];

    public static function map(string $status): ?int
    {
        return self::MAP[strtolower($status)] ?? null;
    }
}
