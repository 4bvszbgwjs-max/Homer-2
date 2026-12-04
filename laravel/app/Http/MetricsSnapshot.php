<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Support\Facades\DB;
use Throwable;

final class MetricsSnapshot
{
    public function __construct(private readonly MetricsController $collector) {}

    public function current(): ?string
    {
        try {
            $row = DB::table('metrics_snapshots')->where('name', 'prometheus')->first();
        } catch (Throwable) {
            return null;
        }
        if ($row === null || ! is_string($row->body ?? null)) {
            return null;
        }

        $updatedAt = strtotime((string) ($row->updatedAt ?? ''));
        $ttl = max(1, (int) config('homer.metrics_snapshot_ttl', 120));

        return $updatedAt !== false && (time() - $updatedAt) <= $ttl ? $row->body : null;
    }

    public function refresh(): string
    {
        $body = $this->collector->collectMetrics();
        DB::table('metrics_snapshots')->updateOrInsert(
            ['name' => 'prometheus'],
            ['body' => $body, 'updatedAt' => now()],
        );

        return $body;
    }
}
