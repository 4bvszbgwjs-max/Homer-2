<?php

declare(strict_types=1);

namespace App\Http;

use App\Notifications\Resource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class MetricsController
{
    private const STATUSES = ['NEW', 'READY', 'SENDING', 'SENT', 'UNSENT', 'UNDELIVERED', 'EXPIRED', 'DELIVERED', 'READ'];

    public function __invoke(Request $request, MetricsSnapshot $snapshots): Response
    {
        $token = (string) config('homer.metrics_token');
        abort_if($token === '', 401, 'Monitoring token is not configured.', ['WWW-Authenticate' => 'Bearer']);
        abort_if(! hash_equals($token, (string) $request->bearerToken()),
            401, 'Authentication required.', ['WWW-Authenticate' => 'Bearer']);

        $body = $snapshots->current();
        if ($body === null) {
            $seconds = config('homer.metrics_cache_seconds');
            $body = $seconds > 0
                ? Cache::remember('homer:metrics:v1', $seconds, $this->collectMetrics(...))
                : $this->collectMetrics();
        }

        return response($body, 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    public function collectMetrics(): string
    {
        $channels = [];
        $statuses = [];
        if (config('homer.metrics_channel_breakdown', true)) {
            $sendings = DB::select(<<<'SQL'
                SELECT channels.code AS channel, sendings.status, count(sendings.id) AS total
                FROM channels
                LEFT JOIN sendings ON sendings.channel = channels.code
                GROUP BY GROUPING SETS ((channels.code), (sendings.status))
                ORDER BY channels.code, sendings.status
                SQL);
            foreach ($sendings as $row) {
                if ($row->channel !== null) {
                    $channels[$row->channel] = $row->total;
                } elseif ($row->status !== null) {
                    $statuses[$row->status] = $row->total;
                }
            }
        } else {
            // Skip the per-channel aggregate on large tables and keep the status gauge.
            $statuses = DB::table('sendings')->select('status')->selectRaw('count(*) as total')
                ->groupBy('status')->pluck('total', 'status')->all();
        }
        $messages = Resource::Message->query()->select('status')->selectRaw('count(*) as total')
            ->groupBy('status')->pluck('total', 'status')->all();
        $ages = [];
        foreach (DB::select(<<<'SQL'
            SELECT channel, max(extract(epoch from (now() - "mustBeSend"))) AS age
            FROM sendings
            WHERE NOT "isDeleted" AND status IN (0, 1) AND destination <> ''
                AND expire > now() AND "mustBeSend" <= now()
                AND ("retryAt" IS NULL OR "retryAt" <= now())
            GROUP BY channel
            SQL) as $row) {
            $ages[$row->channel] = (int) round((float) $row->age);
        }
        $failures = [];
        foreach (DB::select(<<<'SQL'
            SELECT channel, count(*) AS total
            FROM sendings
            WHERE NOT "isDeleted" AND status IN (4, 5) AND "deliveryError" IS NOT NULL
                AND "updatedAt" >= now() - interval '24 hours'
            GROUP BY channel
            SQL) as $row) {
            $failures[$row->channel] = (int) $row->total;
        }

        return $this->gauge('homer_messages_statistics', 'Statistics of messages by statuses', 'Status', $this->statusCounts($messages))
            .$this->gauge('homer_sendings_statistics_status', 'Statistics of sendings by statuses and type of channels', 'Status', $this->statusCounts($statuses))
            .$this->gauge('homer_sendings_statistics_channel', 'Statistics of sendings by statuses and type of channels', 'Channel', $channels)
            .$this->gauge('homer_sendings_ready_age_seconds', 'Age of the oldest ready sending by channel', 'Channel', $ages)
            .$this->gauge('homer_sendings_failed_24h', 'Undelivered or unsent sendings in the last 24 hours', 'Channel', $failures);
    }

    private function statusCounts(array $counts): array
    {
        $result = [];
        foreach (self::STATUSES as $code => $label) {
            $result[$label] = $counts[$code] ?? 0;
        }

        return $result;
    }

    private function gauge(string $name, string $help, string $label, iterable $counts): string
    {
        $output = "# HELP $name $help\n# TYPE $name gauge\n";
        foreach ($counts as $value => $count) {
            $escaped = strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n']);
            $output .= sprintf("%s{%s=\"%s\"} %d\n", $name, $label, $escaped, $count);
        }

        return $output;
    }
}
