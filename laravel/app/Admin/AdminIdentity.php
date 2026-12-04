<?php

declare(strict_types=1);

namespace App\Admin;

final class AdminIdentity
{
    public function __construct(
        public readonly string $login,
        public readonly string $role,
        public readonly ?int $id = null,
    ) {}
}
