<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

final class PrepareSendings
{
    public function __construct(private readonly ScenarioRouting $routing) {}

    public function batch(int $limit, ?int $sendingsLimit = null): int
    {
        $sendingsLimit = max(1, $sendingsLimit ?? (int) config('homer.prepare_sendings_limit', 5000));

        return DB::transaction(function () use ($limit, $sendingsLimit): int {
            $now = now();
            $messages = Resource::Message->query()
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
                ->flatMap(fn ($value): array => [(string) $value, (string) SensitiveData::decrypt((string) $value)])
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
            $metadataByMessage = [];
            $plainMessageFields = [];
            $invalidMessages = [];
            $events = [];
            foreach ($active as $message) {
                try {
                    $channels = MessagePayload::channels((string) $message->channels);
                    $plainMessage = SensitiveData::decryptMessage(clone $message);
                    $plainMessageFields[$message->id] = get_object_vars($plainMessage);
                    $metadataByMessage[$message->id] = MessagePayload::metadata(
                        (string) ($plainMessageFields[$message->id]['metadata'] ?? ''),
                    );
                } catch (InvalidMessagePayload $error) {
                    $invalidMessages[$message->id] = true;
                    $processed++;
                    Resource::Message->query()->where('id', $message->id)
                        ->update([
                            'status' => Status::Unsent->value,
                            'channels' => DB::raw("'[]'::jsonb"),
                            'updatedAt' => $now,
                        ]);
                    $events[] = [
                        'initiator' => 'homer:prepare',
                        'timestamp' => $now,
                        'level' => 40,
                        'event' => 'message_payload_invalid_'.$error->field,
                        'tracing' => 'message_id='.$message->id,
                    ];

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
            foreach ($active as $message) {
                if (isset($invalidMessages[$message->id])) {
                    continue;
                }
                $recipientRow = $recipients->get($message->recipientId);
                $recipient = $recipientRow === null ? null : SensitiveData::decryptRecipient(clone $recipientRow);
                $recipientFields = $recipient === null ? [] : get_object_vars($recipient);
                if ((bool) config('homer.enforce_consent', true)
                    && (int) $message->type === 2
                    && ! ($recipientFields['isSubscribe'] ?? false)) {
                    Resource::Message->query()->where('id', $message->id)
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
                        'tracing' => 'message_id='.$message->id,
                    ];
                    $processed++;

                    continue;
                }
                $explicitScenario = $message->scenario_id;
                $plainFields = $plainMessageFields[$message->id] ?? [];
                /** @var object|null $scenario */
                $scenario = $explicitScenario === null ? $defaults->get($message->type) : $byUuid->get($explicitScenario);
                [$first, $every] = $scenarioRules[$scenario?->uuid] ?? [[], []];
                $metadata = $metadataByMessage[$message->id] ?? [];
                $rules = $this->routing->selectChannels($first, $every, $recipient, $available, $metadata);
                $channels = $scenario === null && $explicitScenario === null
                    ? $requestedChannels[$message->id]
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
                        'message' => $message->id,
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
                    if (count($sendings) === 500) {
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
                        'tracing' => 'message_id='.$message->id,
                    ];
                }

                $prepared[] = [
                    'id' => $message->id,
                    'channels' => $channels,
                    'scenario_id' => $explicitScenario ?? $scenario->uuid ?? null,
                    'type' => $scenario ? $scenario->messageType : $message->type,
                ];
                $processed++;
                $createdTotal += $created;
                if ($createdTotal >= $sendingsLimit) {
                    break;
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
}
