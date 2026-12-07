<?php

declare(strict_types=1);

namespace App\Http;

use App\Notifications\DeliverSendings;
use App\Notifications\MessageIntake;
use App\Notifications\NotificationRecords;
use App\Notifications\Resource;
use App\Notifications\SensitiveData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class NotificationController
{
    private const DEFAULT_PAGE_SIZE = 100;

    public function index(Request $request, string $resource): JsonResponse
    {
        $resource = Resource::from($resource);
        $query = $resource->query();
        $rules = ['page' => 'integer|min:1', 'limit' => 'integer|min:1|max:1000'];
        foreach ($resource->filters() as $field) {
            $rules[$field] = match ($field) {
                'id', 'status', 'type', 'message', 'messageType', 'level' => 'integer',
                'isDeleted', 'byDefault' => 'in:0,1,true,false,True,False',
                'uuid' => $resource === Resource::Message ? 'uuid' : 'string|max:200',
                default => 'string|max:200',
            };
        }
        foreach ($resource->dates() as $field) {
            $rules[$field.'_after'] = 'date';
            $rules[$field.'_before'] = 'date';
        }
        $filters = Validator::make($request->query(), $rules)->validate();

        foreach ($resource->filters() as $field) {
            if (isset($filters[$field])) {
                $value = in_array($field, ['isDeleted', 'byDefault'], true) ? filter_var($filters[$field], FILTER_VALIDATE_BOOLEAN) : $filters[$field];
                if (in_array($field, ['subject', 'recipientId', 'phone', 'email', 'name', 'destination'], true)) {
                    $value = SensitiveData::encryptDeterministic((string) $value);
                }
                $query->where($field, $value);
            }
        }
        foreach ($resource->dates() as $field) {
            foreach (['_after' => '>=', '_before' => '<='] as $suffix => $operator) {
                if (isset($filters[$field.$suffix])) {
                    $query->where($field, $operator, $filters[$field.$suffix]);
                }
            }
        }

        $limit = (int) ($filters['limit'] ?? self::DEFAULT_PAGE_SIZE);
        $page = (int) ($filters['page'] ?? 1);
        if ($resource === Resource::EventLog) {
            $query->orderByDesc('timestamp')->orderByDesc('id');
        } else {
            $query->orderBy($resource->key());
        }
        $total = $request->boolean('with_total') ? (clone $query)->count() : null;
        $result = $query->simplePaginate($limit, ['*'], 'page', $page);
        abort_if($page > 1 && $result->isEmpty(), 404);
        $meta = ['limit' => $limit, 'page' => $page, 'has_more' => $result->hasMorePages()];
        if ($total !== null) {
            $meta['total'] = $total;
        }

        return response()->json([
            'meta' => $meta,
            'data' => array_map($resource->serialize(...), $result->items()),
        ]);
    }

    public function show(string $resource, string $key): JsonResponse
    {
        $resource = Resource::from($resource);
        abort_if($resource->key() === 'id' && filter_var($key, FILTER_VALIDATE_INT) === false, 404);
        $row = $resource->query()->where($resource->key(), $key)->first();
        abort_if($row === null, 404);

        return $this->respond($resource->serialize($row));
    }

    public function createMessage(Request $request, MessageIntake $intake): JsonResponse
    {
        $payload = $this->payload($request);
        $created = $intake->create($payload);

        return response()->json([
            'meta' => ['submitted' => count($payload), 'created' => count($created), 'duplicates' => count($payload) - count($created)],
            'data' => $created,
        ]);
    }

    public function removeMessages(Request $request, NotificationRecords $records): JsonResponse
    {
        $ids = $this->validatedKeys($request, 'uuid', 'uuid');
        DB::transaction(function () use ($ids, $records): void {
            $messageIds = Resource::Message->query()->whereIn('uuid', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
            $sendings = Resource::Sending->query()->whereIn('message', $messageIds);
            $records->lockIdleSendingsForMessages($sendings);
            $sendings->delete();
            Resource::Message->query()->whereIn('id', $messageIds)->delete();
        }, 3);

        return $this->respond(true);
    }

    public function removeSendings(Request $request, NotificationRecords $records): JsonResponse
    {
        $ids = $this->validatedKeys($request, 'id', 'integer');
        $records->deleteSendings(Resource::Sending->query()->whereIn('id', $ids));

        return $this->respond(true);
    }

    public function updateSendingStatus(Request $request, NotificationRecords $records): JsonResponse
    {
        $items = $this->payload($request);
        foreach ($items as $key => $item) {
            $item = array_change_key_case($item, CASE_LOWER);
            $status = $item['status'] ?? null;
            $items[$key] = [
                'uuid' => $item['uuid'] ?? $item['messageuuid'] ?? null,
                'channel' => $item['channel'] ?? null,
                'status' => is_string($status) ? (CallbackStatus::map($status) ?? $status) : $status,
            ];
        }
        $validated = Validator::make(['items' => $items], [
            'items' => 'array|max:1000',
            'items.*.uuid' => 'required|string|max:200',
            'items.*.channel' => 'nullable|string|max:50',
            'items.*.status' => 'required|integer|between:3,8',
        ])->validate();
        $callbackChannels = $request->attributes->get('callback_channels');
        if (is_array($callbackChannels)) {
            foreach ($validated['items'] as $item) {
                if (! is_string($item['channel']) || ! in_array($item['channel'], $callbackChannels, true)) {
                    abort(403);
                }
            }
        }

        $result = DB::transaction(function () use ($validated, $records): array {
            if ($validated['items'] === []) {
                return [];
            }
            $updated = [];
            $changes = [];
            [$unscoped, $scoped] = collect($validated['items'])->partition(fn (array $item) => $item['channel'] === null);
            $sendings = Resource::Sending->query()->where(function ($query) use ($unscoped, $scoped): void {
                if ($unscoped->isNotEmpty()) {
                    $query->whereIn('uuid', $unscoped->pluck('uuid')->uniqueStrict()->values());
                }
                foreach ($scoped as $item) {
                    $query->orWhere(fn ($target) => $target->where('uuid', $item['uuid'])->where('channel', $item['channel']));
                }
            });
            $parentIds = (clone $sendings)->whereNotNull('message')->distinct()->pluck('message');
            $parents = Resource::Message->query()->whereIn('id', $parentIds)->orderBy('id')->lockForUpdate()->pluck('id');
            // Follow the worker's lock order. A callback must not change a claimed row's status.
            $locked = $records->lockIdleSendings($sendings);
            $lockedParents = $parents->flip();
            // Another request can reassign a sending while the callback is waiting on a parent lock.
            abort_if($locked->contains(
                fn (object $sending) => $sending->message !== null && ! $lockedParents->has($sending->message),
            ), 409);
            $byUuid = $locked->groupBy('uuid');

            foreach ($validated['items'] as $item) {
                $matches = $byUuid->get($item['uuid'], collect());
                if (isset($item['channel'])) {
                    $matches = $matches->whereStrict('channel', $item['channel']);
                }
                abort_if($matches->count() > 1, 409);
                if ($matches->isEmpty()) {
                    continue;
                }
                $sending = $matches->first();
                $status = (int) $item['status'];
                $current = $changes[$sending->id]['status'] ?? $sending->status;
                // Evaluate repeated entries in their original order against the locked or staged status.
                if ($status < 8 && $current > ($status < 7 ? 6 : 7)) {
                    continue;
                }
                $changes[$sending->id] = ['id' => $sending->id, 'status' => $status];
                $updated[] = ['uuid' => $item['uuid'], 'status' => $status];
            }

            if ($changes !== []) {
                DB::update(<<<'SQL'
                    UPDATE sendings AS s
                    SET status = batch.status, "updatedAt" = ?
                    FROM jsonb_to_recordset(CAST(? AS jsonb)) AS batch(id bigint, status smallint)
                    WHERE s.id = batch.id
                    SQL, [now(), json_encode(array_values($changes), JSON_THROW_ON_ERROR)]);
            }

            DeliverSendings::refreshMessages($parents->all());

            return $updated;
        }, 3);

        return $this->respond($result);
    }

    private function validatedKeys(Request $request, string $key, string $rule): array
    {
        $validated = Validator::make(['items' => $this->payload($request)], [
            'items' => 'array|max:1000',
            "items.*.$key" => "required|$rule",
        ])->validate();

        return array_column($validated['items'], $key);
    }

    private function payload(Request $request): array
    {
        return array_map('get_object_vars', JsonPayload::objects($request->getContent()));
    }

    private function respond(mixed $data): JsonResponse
    {
        return response()->json(['meta' => (object) [], 'data' => $data]);
    }
}
