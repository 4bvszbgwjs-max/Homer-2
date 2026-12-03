<?php

declare(strict_types=1);

namespace App\Notifications;

use JsonException;

final class MessagePayload
{
    /**
     * @return list<string>
     */
    public static function channels(string $json): array
    {
        $value = self::decode($json, 'channels');
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidMessagePayload('channels');
        }
        foreach ($value as $channel) {
            if (! is_string($channel) || $channel === '') {
                throw new InvalidMessagePayload('channels');
            }
        }

        return array_values(array_unique($value));
    }

    /**
     * @return array<string|int, mixed>
     */
    public static function metadata(string $json): array
    {
        $value = self::decode($json, 'metadata');
        if (! is_array($value)) {
            throw new InvalidMessagePayload('metadata');
        }

        return $value;
    }

    private static function decode(string $json, string $field): mixed
    {
        try {
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidMessagePayload($field);
        }
    }
}
