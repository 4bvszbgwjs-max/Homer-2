<?php

declare(strict_types=1);

namespace App\Notifications;

use RuntimeException;

final class InvalidMessagePayload extends RuntimeException
{
    public function __construct(public readonly string $field)
    {
        parent::__construct('invalid_message_payload_'.$field);
    }
}
