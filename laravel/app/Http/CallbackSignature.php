<?php

declare(strict_types=1);

namespace App\Http;

final class CallbackSignature
{
    public static function expected(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(
        string $secret,
        string $timestamp,
        string $body,
        string $signature,
        ?int $now = null,
    ): bool {
        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1
            || abs(($now ?? time()) - (int) $timestamp) > 300) {
            return false;
        }

        return hash_equals(self::expected($secret, $timestamp, $body), $signature);
    }
}
