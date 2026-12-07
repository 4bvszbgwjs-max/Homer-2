<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

final class PrepareSendings
{
    private const MESSAGE_CHUNK = 100;

    private const SENDING_CHUNK = 100;

    public function __construct(private readonly ScenarioRouting $routing) {}

    public function batch(int $limit, ?int $sendingsLimit = null): int
    {
        $sendingsLimit = max(1, $sendingsLimit ?? (int) config('homer.prepare_sendings_limit', 5000));

        return DB::transaction(function () use ($limit, $sendingsLimit): int {
            $now = now();
            $messages = Resource::Message->query()
                ->select([
                    'id', 'expire', 'mustBeSend', 'recipientId', 'scenario_id', 'type', 'channels',
                ])
                ->where('status', Status::New->value)->where('isDeleted', false)
                ->orderBy('id')->limit($limit)->lock('for update skip locked')->get();
            if ($messages->isEmpty()) {
                return 0;
            }

            [$expired, $active] = $messages->partition(fn ($message) => Carbon::parse($message->expire)->lte($now));
            if ($expired->isNotEmpty()) {
                Resource::Message->query()->whereIn('id', $expired->pluck('id'))
                    ->update(['status' => Status::Expired->value, 'updatedAt' => $now]);
            }
            $processed = $expired->count();
            if ($active->isEmpty()) {
                return $processed;
            }

            $recipientLookups = $active->pluck('recipientId')->unique()->values()
                ->flatMap(function ($value): array {
                    $raw = (string) $value;
                    $values = [$raw];
                    try {
                        $values[] = (string) SensitiveData::decrypt($raw);
                    } catch (DecryptException|SensitiveDataException) {
                        // A legacy corrupt value must not abort preparation for the
                        // whole batch. The message is quarantined in the main loop.
                    }

                    return $values;
                })
                ->unique()->values();
            $recipients = Resource::Recipient->query()
                ->whereIn('phone', $recipientLookups)
                ->where('isDeleted', false)->get()->keyBy('phone');
            $explicitIds = $active->pluck('scenario_id')->filter()->unique()->values();
            $types = $active->pluck('type')->filter(fn ($type) => $type !== null)->unique()->values();
            $scenarios = Resource::Scenario->query()->where('isDeleted', false)
                ->where(fn ($query) => $query->whereIn('uuid', $explicitIds)
                    ->orWhere(fn ($defaults) => $defaults->where('byDefault', true)->whereIn('messageType', $types)))
                ->orderBy('id')->get();
            $byUuid = $scenarios->keyBy('uuid');
            $defaults = $scenarios->where('byDefault', true)->whereNotNull('messageType')
                ->unique('messageType')->keyBy('messageType');

            $scenarioRules = [];
            $codes = [];
            foreach ($scenarios as $scenario) {
                try {
                    $first = json_decode($scenario->channelsFirstOf, true, flags: JSON_THROW_ON_ERROR);
                    $every = json_decode($scenario->channelsEveryOf, true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    logger()->warning('Scenario rules are invalid JSON.', ['scenario_id' => $scenario->id]);
                    $first = [];
                    $every = [];
                }
                $first = is_array($first) ? $first : [];
                $every = is_array($every) ? $every : [];
                $scenarioRules[$scenario->uuid] = [$first, $every];
                foreach ([...$first, ...$every] as $rule) {
                    if (is_array($rule) && ($rule['isActive'] ?? false) && is_string($rule['channel'] ?? null)) {
                        $codes[$rule['channel']] = true;
                    }
                }
            }
            $requestedChannels = [];
            $invalidMessages = [];
            $events = [];
            foreach ($active as $message) {
                try {
                    $channels = MessagePayload::channels((string) $message->channels);
                } catch (InvalidMessagePayload $error) {
                    $invalidMessages[$message->id] = true;
                    $processed++;
                    $this->rejectMessage(
                        $message->id,
                        $error->field,
                        $now,
                        $events,
                    );

                    continue;
                }
                $requestedChannels[$message->id] = $channels;
                foreach ($channels as $code) {
                    $codes[$code] = true;
                }
            }
            /** @var Collection<string, string> $available */
            $available = new Collection;
            foreach (array_chunk(array_keys($codes), 1000) as $chunk) {
                $available = $available->union(Resource::Channel->query()->whereIn('code', $chunk)
                    ->where('isDeleted', false)->pluck('sender', 'code'));
            }

            $sendings = [];
            $prepared = [];
            $createdTotal = 0;
            // The first query intentionally selects only routing metadata. Large
            // content/blob columns are loaded in small chunks below, so a full
            // prepare batch cannot hold every 256 KiB payload in memory at once.
            $activeIds = $active->pluck('id')->all();
            foreach (array_chunk($activeIds, self::MESSAGE_CHUNK) as $idChunk) {
                $rows = Resource::Message->query()
                    ->whereIntegerInRaw('id', $idChunk)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');
                foreach ($idChunk as $id) {
                    $message = $rows->get($id);
                    if ($message === null || isset($invalidMessages[$id])) {
                        continue;
                    }
                    try {
                        $plainMessage = SensitiveData::decryptMessage(clone $message);
                        $plainFields = get_object_vars($plainMessage);
                        $metadata = MessagePayload::metadata((string) ($plainFields['metadata'] ?? ''));
                    } catch (InvalidMessagePayload|DecryptException|SensitiveDataException $error) {
                        $processed++;
                        $this->rejectMessage(
                            $id,
                            $error instanceof InvalidMessagePayload ? $error->field : 'encrypted_payload',
                            $now,
                            $events,
                        );

                        continue;
                    }
                    $recipientRow = $recipients->get($message->recipientId);
                    try {
                        $recipient = $recipientRow === null ? null : SensitiveData::decryptRecipient(clone $recipientRow);
                    } catch (DecryptException|SensitiveDataException) {
                        $processed++;
                        $this->rejectMessage($id, 'recipient_encrypted_payload', $now, $events);

                        continue;
                    }
                    $recipientFields = $recipient === null ? [] : get_object_vars($recipient);
                    $explicitScenario = $message->scenario_id;
                    /** @var object|null $scenario */
                    $scenario = $explicitScenario === null ? $defaults->get($message->type) : $byUuid->get($explicitScenario);
                    $consentType = data_get($scenario, 'messageType') ?? $message->type;
                    if ((bool) config('homer.enforce_consent', true)
                        && (int) $consentType === 2
                        && ! ($recipientFields['isSubscribe'] ?? false)) {
                        Resource::Message->query()->where('id', $id)
                            ->update([
                                'status' => Status::Unsent->value,
                                'channels' => DB::raw("'[]'::jsonb"),
                                'updatedAt' => $now,
                            ]);
                        $events[] = [
                            'initiator' => 'homer:prepare',
                            'timestamp' => $now,
                            'level' => 40,
                            'event' => 'consent_missing',
                            'tracing' => 'message_id='.$id,
                        ];
                        $processed++;

                        continue;
                    }
                    [$first, $every] = $scenarioRules[$scenario?->uuid] ?? [[], []];
                    $rules = $this->routing->selectChannels($first, $every, $recipient, $available, $metadata);
                    $channels = $scenario === null && $explicitScenario === null
                        ? $requestedChannels[$id]
                        : array_map('strval', array_keys($rules));
                    $created = 0;
                    foreach (array_unique($channels) as $code) {
                        $sender = $available->get($code);
                        if ($sender === null) {
                            continue;
                        }
                        $rule = $rules[$code] ?? [];
                        $destination = $this->routing->destination($metadata, $recipient, $rule, $sender);
                        if ($destination === null) {
                            continue;
                        }
                        $sendings[] = SensitiveData::encryptSendingFields([
                            'uuid' => '',
                            'idempotencyKey' => (string) Str::uuid(),
                            'message' => $id,
                            'channel' => $code,
                            'destination' => $destination,
                            'content' => $plainFields[$rule['contentField'] ?? 'content'] ?? '',
                            'subject' => $plainFields['subject'] ?? '',
                            'expire' => $message->expire,
                            'mustBeSend' => $message->mustBeSend,
                            'status' => Status::New->value,
                            'createdAt' => $now,
                            'updatedAt' => $now,
                        ]);
                        $created++;
                        if (count($sendings) === self::SENDING_CHUNK) {
                            Resource::Sending->query()->insert($sendings);
                            $sendings = [];
                        }
                    }

                    if ($created === 0) {
                        $events[] = [
                            'initiator' => 'homer:prepare',
                            'timestamp' => $now,
                            'level' => 40,
                            'event' => $this->missingReason($explicitScenario, $scenario, $channels),
                            'tracing' => 'message_id='.$id,
                        ];
                    }

                    $prepared[] = [
                        'id' => $id,
                        'channels' => $channels,
                        'scenario_id' => $explicitScenario ?? $scenario->uuid ?? null,
                        'type' => $scenario ? $scenario->messageType : $message->type,
                    ];
                    $processed++;
                    $createdTotal += $created;
                    unset($plainMessage, $plainFields, $metadata);
                    if ($createdTotal >= $sendingsLimit) {
                        break 2;
                    }
                }
            }

            if ($sendings !== []) {
                Resource::Sending->query()->insert($sendings);
            }

            $status = DeliverSendings::AGGREGATE_STATUS_SQL;
            foreach (array_chunk($prepared, 500) as $chunk) {
                DB::update(<<<SQL
                    UPDATE messages AS m
                    SET status = $status, channels = batch.channels,
                        scenario_id = batch.scenario_id, type = batch.type, "updatedAt" = ?
                    FROM jsonb_to_recordset(CAST(? AS jsonb))
                        AS batch(id bigint, channels jsonb, scenario_id uuid, type smallint)
                    CROSS JOIN LATERAL (
                        SELECT min(s.status) AS earliest, min(s.status) FILTER (WHERE s.status BETWEEN 4 AND 6) AS failure
                        FROM sendings AS s
                        WHERE s.message = batch.id AND NOT s."isDeleted"
                    ) AS summary
                    WHERE m.id = batch.id
                    SQL, [$now, json_encode($chunk, JSON_THROW_ON_ERROR)]);
            }

            if ($events !== []) {
                Resource::EventLog->query()->insert($events);
            }

            return $processed;
        }, 3);
    }

    /**
     * Explain why a prepared message produced no sendings instead of letting it turn
     * into a silent "not sent" status.
     */
    private function missingReason(?string $explicitScenario, ?object $scenario, array $channels): string
    {
        if ($explicitScenario !== null && $scenario === null) {
            return 'scenario_missing';
        }
        if ($scenario !== null) {
            return 'scenario_no_channels';
        }
        if ($channels === []) {
            return 'no_channels';
        }

        return 'channel_unavailable';
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function rejectMessage(int $id, string $field, CarbonInterface $now, array &$events): void
    {
        Resource::Message->query()->where('id', $id)
            ->update([
                'status' => Status::Unsent->value,
                'channels' => DB::raw("'[]'::jsonb"),
                'updatedAt' => $now,
            ]);
        $events[] = [
            'initiator' => 'homer:prepare',
            'timestamp' => $now,
            'level' => 40,
            'event' => 'message_payload_invalid_'.$field,
            'tracing' => 'message_id='.$id,
        ];
    }
}
