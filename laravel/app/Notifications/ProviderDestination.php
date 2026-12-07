<?php

declare(strict_types=1);

namespace App\Notifications;

final class ProviderDestination
{
    public static function email(string $value): string
    {
        self::rejectControls($value);
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new DeliveryFailure('invalid_destination');
        }

        return $value;
    }

    public static function subject(string $value): string
    {
        self::rejectControls($value);
        if (mb_strlen($value) > 200) {
            throw new DeliveryFailure('invalid_subject');
        }

        return $value;
    }

    public static function telegram(string $value): string
    {
        self::rejectControls($value);
        if (preg_match('/\A(?:-?[1-9][0-9]*|@[A-Za-z0-9_]{5,})\z/D', $value) !== 1) {
            throw new DeliveryFailure('invalid_destination');
        }

        return $value;
    }

    public static function phone(string $value): string
    {
        self::rejectControls($value);
        if ($value === '' || mb_strlen($value) > 200) {
            throw new DeliveryFailure('invalid_destination');
        }

        return $value;
    }

    public static function token(string $value): string
    {
        self::rejectControls($value);
        if ($value === '' || mb_strlen($value) > 200) {
            throw new DeliveryFailure('invalid_destination');
        }

        return $value;
    }

    private static function rejectControls(string $value): void
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new DeliveryFailure('invalid_destination');
        }
    }
}
