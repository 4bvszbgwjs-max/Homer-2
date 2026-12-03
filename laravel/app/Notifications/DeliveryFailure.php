<?php

declare(strict_types=1);

namespace App\Notifications;

use RuntimeException;

final class DeliveryFailure extends RuntimeException
{
    public function __construct(
        string $reason,
        public readonly bool $retry = false,
        public readonly bool $uncertain = false,
        public readonly ?int $retryAfter = null,
    )
    {
        parent::__construct($reason);
    }
}
