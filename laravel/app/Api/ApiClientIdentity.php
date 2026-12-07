<?php

declare(strict_types=1);

namespace App\Api;

final class ApiClientIdentity
{
    public const SCOPES = [
        'messages:read',
        'messages:write',
        'recipients:read',
        'recipients:write',
        'directory:read',
        'directory:write',
        'channels:admin',
    ];

    /** @param list<string> $scopes */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly array $scopes,
        public readonly bool $legacy = false,
    ) {}

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function actor(): string
    {
        return mb_substr('api:'.$this->name, 0, 64);
    }
}
