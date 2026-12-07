<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Admin\AdminIdentity;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ExportJobs
{
    public function __construct(private readonly AdminSpreadsheet $sheets) {}

    public function enqueue(Resource $resource, string $format, string $requestedBy, ?int $requestedById = null): int
    {
        if (! in_array($format, ['csv', 'json', 'xlsx'], true)) {
            throw new \InvalidArgumentException('unsupported_export_format');
        }
        // The synchronous path has a row cap; the queue must enforce the same cap.
        $this->sheets->assertExportable($resource);

        return (int) DB::table('export_jobs')->insertGetId([
            'resource' => $resource->value,
            'format' => $format,
            'status' => 'queued',
            'requestedBy' => $requestedBy,
            'requestedById' => $requestedById,
            'attempts' => 0,
            'createdAt' => now(),
        ]);
    }

    public function batch(int $limit): int
    {
        $this->releaseExpired();
        $handled = 0;
        while ($handled < $limit && ($job = $this->claim()) !== null) {
            $handled++;
            try {
                $resource = Resource::from((string) $job->resource);
                $path = $this->write($resource, (string) $job->format, (int) $job->id);
                DB::table('export_jobs')->where('id', $job->id)->update([
                    'status' => 'ready',
                    'path' => $path,
                    'error' => null,
                    'leaseUntil' => null,
                    'completedAt' => now(),
                    'updatedAt' => now(),
                ]);
            } catch (Throwable $error) {
                $attempts = (int) $job->attempts;
                $failed = $attempts >= $this->maxAttempts();
                DB::table('export_jobs')->where('id', $job->id)->update([
                    'status' => $failed ? 'failed' : 'queued',
                    'path' => null,
                    'error' => $error::class,
                    'leaseUntil' => $failed ? null : now()->addSeconds($this->retryDelay($attempts)),
                    'completedAt' => $failed ? now() : null,
                    'updatedAt' => now(),
                ]);
            }
        }

        return $handled;
    }

    /**
     * Remove completed jobs and their files after the retention period.
     */
    public function cleanup(?int $days = null): int
    {
        $days = max(1, $days ?? (int) config('homer.export_retention_days', 7));
        $cutoff = now()->subDays($days);
        $rows = DB::table('export_jobs')
            ->whereNotNull('completedAt')
            ->where('completedAt', '<', $cutoff)
            ->orderBy('id')
            ->limit(1000)
            ->get(['id', 'path']);
        $removed = 0;
        foreach ($rows as $row) {
            $this->removeFile((string) ($row->path ?? ''));
            DB::table('export_jobs')->where('id', $row->id)->delete();
            $removed++;
        }

        return $removed;
    }

    /** @return array<string, mixed>|null */
    public function ready(int $id): ?array
    {
        $row = DB::table('export_jobs')->where('id', $id)->where('status', 'ready')->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Downloading an export is scoped to its author. Administrators may inspect
     * any export for support and incident handling.
     *
     * @return array<string, mixed>|null
     */
    public function readyFor(int $id, AdminIdentity $actor): ?array
    {
        $row = DB::table('export_jobs')->where('id', $id)->where('status', 'ready')->first();
        if ($row === null) {
            return null;
        }
        if ($actor->role === 'admin') {
            return (array) $row;
        }
        if ($row->requestedById !== null) {
            return (int) $row->requestedById === $actor->id ? (array) $row : null;
        }

        return $row->requestedBy === $actor->login ? (array) $row : null;
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public function listFor(AdminIdentity $actor, int $limit = 50): \Illuminate\Support\Collection
    {
        $query = DB::table('export_jobs')->orderByDesc('id')->limit(max(1, min(200, $limit)));
        if ($actor->role !== 'admin') {
            $query->where(function ($scope) use ($actor): void {
                $scope->where('requestedById', $actor->id);
                if ($actor->id === null) {
                    $scope->orWhere(fn ($legacy) => $legacy->whereNull('requestedById')->where('requestedBy', $actor->login));
                }
            });
        }

        return $query->get();
    }

    /** @return object{id: int, resource: string, format: string, attempts: int}|null */
    private function claim(): ?object
    {
        $now = now();
        $lease = $now->copy()->addMinutes(5);

        return DB::selectOne(<<<'SQL'
            UPDATE export_jobs
            SET status = 'running', "startedAt" = COALESCE("startedAt", ?), "completedAt" = NULL,
                attempts = attempts + 1, "leaseUntil" = ?, "updatedAt" = ?
            WHERE id = (
                SELECT id FROM export_jobs
                WHERE (
                    (status = 'queued' AND ("leaseUntil" IS NULL OR "leaseUntil" <= ?))
                    OR (status = 'running' AND "leaseUntil" IS NOT NULL AND "leaseUntil" < ?)
                )
                AND attempts < ?
                ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED
            )
            RETURNING *
            SQL, [$now, $lease, $now, $now, $now, $this->maxAttempts()], false);
    }

    private function releaseExpired(): void
    {
        $now = now();
        DB::table('export_jobs')
            ->where('status', 'running')
            ->where('leaseUntil', '<', $now)
            ->where('attempts', '>=', $this->maxAttempts())
            ->update([
                'status' => 'failed',
                'error' => 'lease_expired',
                'leaseUntil' => null,
                'completedAt' => $now,
                'updatedAt' => $now,
            ]);
    }

    private function retryDelay(int $attempts): int
    {
        return min(300, 15 * (2 ** max(0, $attempts - 1)));
    }

    private function maxAttempts(): int
    {
        return max(1, (int) config('homer.export_max_attempts', 3));
    }

    private function removeFile(string $path): void
    {
        if ($path === '') {
            return;
        }
        $root = realpath((string) config('homer.export_dir', storage_path('app/exports')));
        $real = realpath($path);
        if ($root !== false && $real !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            @unlink($real);
        }
    }

    private function write(Resource $resource, string $format, int $id): string
    {
        if (! in_array($format, ['csv', 'json', 'xlsx'], true)) {
            throw new \RuntimeException('unsupported_export_format');
        }
        $dir = (string) config('homer.export_dir', storage_path('app/exports'));
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException('export_directory_unavailable');
        }
        @chmod($dir, 0700);
        $path = $dir.'/'.$resource->value.'-'.$id.'-'.now()->format('YmdHis').'.'.$format;
        if ($format === 'csv') {
            $this->sheets->writeCsvTo($resource, $path);
        } elseif ($format === 'json') {
            $this->writeJson($resource, $path);
        } else {
            $temporary = $this->sheets->writeXlsx($resource);
            if (! rename($temporary, $path)) {
                if (! copy($temporary, $path)) {
                    @unlink($temporary);
                    throw new \RuntimeException('export_file_move_failed');
                }
                @unlink($temporary);
            }
        }

        return ExportCipher::seal($path);
    }

    private function writeJson(Resource $resource, string $path): void
    {
        $output = fopen($path, 'wb');
        if ($output === false) {
            throw new \RuntimeException('export_file_unwritable');
        }
        try {
            fwrite($output, "[\n");
            $separator = '';
            foreach ($resource->query()->lazyById(250, $resource->key()) as $row) {
                fwrite($output, $separator.json_encode(
                    $resource->serialize($row),
                    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                ));
                $separator = ",\n";
            }
            fwrite($output, "\n]\n");
        } finally {
            fclose($output);
        }
    }
}
