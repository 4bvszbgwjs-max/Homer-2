<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DeliverSendings
{
    public const AGGREGATE_STATUS_SQL = <<<'SQL'
        CASE WHEN summary.earliest IS NULL THEN 4
             WHEN summary.earliest < 3 THEN greatest(1, summary.earliest)
             ELSE coalesce(summary.failure, summary.earliest) END
        SQL;

    private const MAX_ATTEMPTS = 4;

    public function __construct(
        private readonly Providers $providers,
        private readonly ProviderCircuitBreaker $breaker,
    ) {}

    public function batch(int $limit): int
    {
        $this->finishStale($limit);
        $handled = 0;
        /** @var list<array{0: object, 1: array<string, mixed>}> $results */
        $results = [];
        // A delivery batch usually touches a handful of channels and messages.
        // Keep them in-process so a 100-row batch does not issue 200 extra queries.
        $channels = [];
        $channelConfigs = [];
        $invalidChannelConfigs = [];
        $messages = [];
        while ($handled < $limit) {
            $sendings = $this->claimBatch($limit - $handled);
            if ($sendings === []) {
                break;
            }
            foreach ($sendings as $sending) {
                $handled++;

                $channelKey = (string) $sending->channel;
                if (! array_key_exists($channelKey, $channels)) {
                    $channels[$channelKey] = Resource::Channel->query()
                        ->where('code', $channelKey)->where('isDeleted', false)->first();
                }
            $channel = $channels[$channelKey];
            if ($channel === null) {
                $results[] = [$sending, ['status' => Status::Unsent->value, 'deliveryError' => 'channel_disabled']];
                continue;
            }

            $configKey = (string) $channel->code;
            if (isset($invalidChannelConfigs[$configKey])) {
                $results[] = [$sending, ['status' => Status::Unsent->value, 'deliveryError' => 'channel_configuration_invalid']];
                continue;
            }
            if (! array_key_exists($configKey, $channelConfigs)) {
                try {
                    $channelConfigs[$configKey] = json_decode(Crypt::decryptString($channel->config), true, flags: JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    $invalidChannelConfigs[$configKey] = true;
                    $results[] = [$sending, ['status' => Status::Unsent->value, 'deliveryError' => 'channel_configuration_invalid']];
                    continue;
                }
            }
            $config = $channelConfigs[$configKey];
            $parentId = $this->parentId($sending);
            $messageKey = $parentId === null ? 'null' : (string) $parentId;
            if (! array_key_exists($messageKey, $messages)) {
                $messages[$messageKey] = Resource::Message->query()->where('id', $parentId)->first();
            }
            $message = $messages[$messageKey];
            if ($message?->isDeleted) {
                $results[] = [$sending, ['status' => Status::Unsent->value, 'deliveryError' => 'message_deleted']];
                continue;
            }

            if ($this->breaker->isOpen($sending->channel)) {
                $results[] = [$sending, [
                    'status' => Status::Ready->value,
                    'retryAt' => $this->breaker->retryAt($sending->channel) ?? now()->addMinute(),
                    'deliveryError' => 'provider_circuit_open',
                    'attempts' => max(0, $sending->attempts - 1),
                ]];
                continue;
            }

            // A batch can run longer than the stale-claim window when a provider is
            // slow. Renew the lease immediately before the provider call so another
            // worker cannot reclaim the sending while this process is still using it.
            if (! $this->renewClaim($sending)) {
                continue;
            }

            try {
                $uuid = $this->providers->send($channel->sender, $config, $sending, $message);
                $result = ['uuid' => $uuid, 'status' => Status::Sent->value, 'deliveryError' => null];
                $this->breaker->success($sending->channel);
            } catch (DeliveryFailure $error) {
                if ($error->retry || $error->providerFailure) {
                    $this->breaker->failure($sending->channel);
                }
                $retry = $error->retry && $sending->attempts < self::MAX_ATTEMPTS;
                $delay = $error->retryAfter ?? $this->retryDelay($sending->attempts);
                $result = [
                    'status' => $retry ? Status::Ready->value : ($error->uncertain ? Status::Undelivered->value : Status::Unsent->value),
                    'retryAt' => $retry ? now()->addSeconds($delay) : null,
                    'deliveryError' => $error->getMessage(),
                ];
            } catch (Throwable $error) {
                logger()->warning('Delivery outcome unknown', ['sending_id' => $sending->id, 'error_class' => $error::class]);
                // The provider may have accepted the request before the connection failed.
                $this->breaker->failure($sending->channel);
                $result = ['status' => Status::Undelivered->value, 'deliveryError' => 'delivery_outcome_unknown'];
            }

                $results[] = [$sending, $result];
            }
        }

        try {
            $this->finishMany($results);
        } finally {
            $this->providers->close();
        }

        return $handled;
    }

    /**
     * Exponential backoff with +/-25% jitter so a provider outage does not release
     * every retry at the same instant.
     */
    private function retryDelay(int $attempts): int
    {
        $base = 15 * (2 ** max(0, $attempts - 1));

        return max(1, (int) round($base * random_int(75, 125) / 100));
    }

    /** @return list<object> */
    private function claimBatch(int $limit): array
    {
        $now = now();

        /** @var list<object> $rows */
        $rows = DB::select(<<<'SQL'
            WITH pending AS (
                SELECT pending.id FROM sendings AS pending
                WHERE pending.status IN (0, 1) AND NOT pending."isDeleted" AND pending.destination <> ''
                    AND pending.expire > ? AND pending."mustBeSend" <= ?
                    AND (pending."retryAt" IS NULL OR pending."retryAt" <= ?)
                    AND NOT EXISTS (
                        SELECT 1 FROM messages
                        WHERE messages.id = pending.message AND messages."isDeleted"
                    )
                ORDER BY pending."mustBeSend", pending.id
                LIMIT ? FOR UPDATE SKIP LOCKED
            )
            UPDATE sendings AS target
            SET status = 2, attempts = attempts + 1, "claimedAt" = ?, "retryAt" = NULL, "updatedAt" = ?
            FROM pending
            WHERE target.id = pending.id
            RETURNING target.*
            SQL, [$now, $now, $now, $limit, $now, $now], false);

        return $rows;
    }

    private function renewClaim(object $sending): bool
    {
        return Resource::Sending->query()
            ->where('id', data_get($sending, 'id'))
            ->where('status', Status::Sending->value)
            ->where('attempts', data_get($sending, 'attempts'))
            ->where('message', $this->parentId($sending))
            ->where('isDeleted', false)
            ->update(['claimedAt' => now(), 'updatedAt' => now()]) > 0;
    }

    private function finishStale(int $limit): void
    {
        $now = now();
        $cutoff = $now->copy()->subMinutes(5);
        $stale = Resource::Sending->query()->where('isDeleted', false)->where(function ($query) use ($now, $cutoff): void {
            $query->where(fn ($ready) => $ready->whereIn('status', [Status::New->value, Status::Ready->value])->where('expire', '<=', $now))
                ->orWhere(fn ($queued) => $queued->where('status', Status::Sending->value)->where(fn ($claim) => $claim
                    ->where('claimedAt', '<=', $cutoff)
                    ->orWhere(fn ($unclaimed) => $unclaimed->whereNull('claimedAt')->where('updatedAt', '<=', $cutoff))));
        })->orderBy('id')->limit($limit)->get();
        if ($stale->isEmpty()) {
            return;
        }
        // One commit for the whole stale batch instead of a commit per row.
        DB::transaction(function () use ($stale): void {
            foreach ($stale as $sending) {
                $this->finish($sending, $sending->status === Status::Sending->value
                    ? ['status' => Status::Undelivered->value, 'deliveryError' => 'delivery_outcome_unknown']
                    : ['status' => Status::Expired->value], stale: true);
            }
        }, 3);
    }

    private function finish(object $sending, array $changes, bool $stale = false): void
    {
        $this->finishMany([[$sending, $changes, $stale]]);
    }

    /**
     * Settle a claimed delivery batch with one parent lock and one aggregate
     * refresh instead of repeating both for every sending.
     *
     * @param list<array{0: object, 1: array<string, mixed>, 2?: bool}> $results
     */
    private function finishMany(array $results): void
    {
        if ($results === []) {
            return;
        }

        $persist = function () use ($results): void {
            $parentIds = [];
            foreach ($results as [$sending]) {
                $parentId = $this->parentId($sending);
                if ($parentId !== null) {
                    $parentIds[] = $parentId;
                }
            }
            $parentIds = array_values(array_unique($parentIds));
            sort($parentIds);
            if ($parentIds !== []) {
                // Keep the same parent-before-sending lock order as callbacks and deletion.
                Resource::Message->query()->whereIntegerInRaw('id', $parentIds)
                    ->orderBy('id')->lockForUpdate()->pluck('id');
            }

            $updatedParents = [];
            $events = [];
            $now = now();
            foreach ($results as $result) {
                [$sending, $changes] = $result;
                $stale = $result[2] ?? false;
                $parentId = $this->parentId($sending);
                $expired = $changes['status'] === Status::Expired->value;
                $query = Resource::Sending->query()->where('id', $sending->id)->where('attempts', $sending->attempts)
                    ->where('message', $parentId)->where('isDeleted', false)
                    ->whereIn('status', $expired ? [Status::New->value, Status::Ready->value] : [Status::Sending->value]);
                if ($stale) {
                    $query->where($expired ? 'expire' : 'claimedAt', $expired ? $sending->expire : $sending->claimedAt)
                        ->where('updatedAt', $sending->updatedAt);
                }
                $updated = $query->update([...$changes, 'claimedAt' => null, 'updatedAt' => $now]);
                if (! $updated) {
                    continue;
                }
                if ($parentId !== null) {
                    $updatedParents[$parentId] = true;
                }
                if (filled($changes['deliveryError'] ?? null)) {
                    $events[] = [
                        'initiator' => 'homer:deliver',
                        'timestamp' => $now,
                        'level' => $changes['status'] === Status::Ready->value ? 30 : 40,
                        'event' => $changes['deliveryError'],
                        'tracing' => 'sending_id='.$sending->id,
                    ];
                }
            }

            self::refreshMessages(array_keys($updatedParents));
            if ($events !== []) {
                Resource::EventLog->query()->insert($events);
            }
        };

        if (DB::connection()->transactionLevel() > 0) {
            $persist();

            return;
        }

        DB::transaction($persist, 3);
    }

    private function parentId(object $sending): ?int
    {
        $value = data_get($sending, 'message');

        return $value === null ? null : (int) $value;
    }

    public static function refreshMessages(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        // Callers lock the parent rows before changing or aggregating their sendings.
        $summary = DB::table('messages as parent')->select('parent.id')->whereIntegerInRaw('parent.id', $ids)
            ->leftJoin('sendings as child', fn ($join) => $join->on('child.message', '=', 'parent.id')->whereRaw('not child."isDeleted"'))
            ->selectRaw('min(child.status) as earliest, min(child.status) filter (where child.status between 4 and 6) as failure')
            ->groupBy('parent.id');
        Resource::Message->query()->joinSub($summary, 'summary', 'messages.id', '=', 'summary.id')
            // Status 0 is the preparation worker's queue. Only preparation can advance these messages.
            ->where('messages.status', '<>', 0)
            ->where(fn ($query) => $query->whereNotNull('summary.earliest')->orWhereNotIn('messages.status', [4, 6]))
            ->updateFrom([
                'status' => DB::raw(self::AGGREGATE_STATUS_SQL),
                'updatedAt' => now(),
            ]);
    }
}
