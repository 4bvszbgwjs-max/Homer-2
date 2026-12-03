<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Support\Facades\DB;
use Throwable;

final class ExportJobs
{
    public function __construct(private readonly AdminSpreadsheet $sheets) {}

    public function enqueue(Resource $resource, string $format, string $requestedBy): int
    {
        return (int) DB::table('export_jobs')->insertGetId([
            'resource' => $resource->value,
            'format' => $format,
            'status' => 'queued',
            'requestedBy' => $requestedBy,
            'createdAt' => now(),
        ]);
    }

    public function batch(int $limit): int
    {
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
                    'completedAt' => now(),
                ]);
            } catch (Throwable $error) {
                DB::table('export_jobs')->where('id', $job->id)->update([
                    'status' => 'failed',
                    'error' => $error::class,
                    'completedAt' => now(),
                ]);
            }
        }

        return $handled;
    }

    /** @return array<string, mixed>|null */
    public function ready(int $id): ?array
    {
        $row = DB::table('export_jobs')->where('id', $id)->where('status', 'ready')->first();

        return $row === null ? null : (array) $row;
    }

    /** @return object{id: int, resource: string, format: string}|null */
    private function claim(): ?object
    {
        return DB::selectOne(<<<'SQL'
            UPDATE export_jobs
            SET status = 'running', "startedAt" = ?, "completedAt" = NULL
            WHERE id = (
                SELECT id FROM export_jobs WHERE status = 'queued'
                ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED
            )
            RETURNING *
            SQL, [now()], false);
    }

    private function write(Resource $resource, string $format, int $id): string
    {
        if (! in_array($format, ['csv', 'json', 'xlsx'], true)) {
            throw new \RuntimeException('unsupported_export_format');
        }
        $dir = (string) config('homer.export_dir', storage_path('app/exports'));
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException('export_directory_unavailable');
        }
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

        return $path;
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
