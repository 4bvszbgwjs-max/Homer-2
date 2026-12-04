<?php

declare(strict_types=1);

namespace App\Admin;

final class AdminSessionPolicy
{
    /**
     * @param array<string, mixed> $session
     */
    public static function expired(array $session, int $now, int $idleSeconds, int $absoluteSeconds): bool
    {
        $createdAt = (int) ($session['createdAt'] ?? 0);
        $lastActivity = (int) ($session['lastActivity'] ?? 0);
        if ($createdAt <= 0 || $lastActivity <= 0) {
            return true;
        }

        return ($now - $lastActivity) > $idleSeconds
            || ($now - $createdAt) > $absoluteSeconds;
    }
}
