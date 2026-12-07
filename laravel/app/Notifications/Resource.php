<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use JsonException;

enum Resource: string
{
    case Channel = 'channel';
    case Message = 'message';
    case Recipient = 'recipient';
    case Scenario = 'scenario';
    case Sending = 'sending';
    case EventLog = 'eventlog';

    public function query(): Builder
    {
        return DB::table($this === self::EventLog ? $this->value : $this->value.'s');
    }

    public function key(): string
    {
        return $this === self::Channel ? 'code' : 'id';
    }

    public function filters(): array
    {
        if ($this === self::EventLog) {
            return ['id', 'initiator', 'level', 'event', 'tracing'];
        }

        return ['id', 'isDeleted', ...match ($this) {
            self::Channel => ['code', 'name', 'sender'],
            self::Message => ['type', 'subject', 'recipientId', 'status', 'uuid', 'eventId'],
            self::Recipient => ['phone', 'email', 'name'],
            self::Scenario => ['messageType', 'byDefault'],
            self::Sending => ['uuid', 'status', 'channel', 'message', 'destination', 'subject'],
        }];
    }

    public function dates(): array
    {
        return match ($this) {
            self::Message, self::Sending => ['createdAt', 'updatedAt', 'expire', 'mustBeSend'],
            self::EventLog => ['timestamp'],
            default => ['createdAt', 'updatedAt'],
        };
    }

    public function serialize(object $row): array
    {
        $data = (array) $row;
        foreach ($this->sensitiveFields() as $field) {
            if (! array_key_exists($field, $data) || ! is_string($data[$field])) {
                continue;
            }
            try {
                $data[$field] = SensitiveData::decrypt($data[$field]);
            } catch (\Throwable $error) {
                logger()->warning('Stored sensitive field could not be decrypted.', [
                    'field' => $field,
                    'error_class' => $error::class,
                ]);
                $data[$field] = null;
            }
        }
        // Preserve the legacy response types without returning stored credentials.
        if ($this === self::Channel) {
            $data['config'] = (object) [];
        }
        if ($this === self::Recipient) {
            $data['applicationFirebaseToken'] = '';
        }
        unset($data['attempts'], $data['claimedAt'], $data['retryAt'], $data['deliveryError']);
        $jsonFields = match ($this) {
            self::Message => ['channels', 'tags', 'metadata'],
            self::Scenario => ['channelsFirstOf', 'channelsEveryOf'],
            default => [],
        };
        foreach ($jsonFields as $field) {
            $data[$field] = $this->decodeJson($data[$field] ?? null, $field);
        }
        $timezone = (string) (config('homer.response_timezone') ?: 'Europe/Moscow');
        foreach ($this->dates() as $field) {
            $date = CarbonImmutable::parse($data[$field])->setTimezone($timezone);
            $data[$field] = $date->format($date->micro === 0 ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP');
        }

        return $data;
    }

    /** @return list<string> */
    private function sensitiveFields(): array
    {
        return match ($this) {
            self::Message => ['subject', 'recipientId', 'content', 'shortContent', 'htmlContent', 'metadata', 'tags'],
            self::Sending => ['subject', 'content', 'destination'],
            self::Recipient => ['phone', 'name', 'email', 'applicationFirebaseToken', 'telegramChatId'],
            default => [],
        };
    }

    private function decodeJson(mixed $value, string $field): mixed
    {
        if ($value === null) {
            return [];
        }
        try {
            return json_decode((string) $value, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            logger()->warning('Stored JSON field is invalid.', [
                'field' => $field,
                'error_class' => $error::class,
            ]);

            return [];
        }
    }
}
