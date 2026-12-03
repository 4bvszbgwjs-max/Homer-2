<?php

declare(strict_types=1);

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PDOException;

final class ReadinessController
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::selectOne('select 1');
        } catch (PDOException) {
            return response()->json(['status' => 'unavailable', 'component' => 'database'], 503);
        }

        if (config('homer.readiness_check_broker') && ! $this->brokerReachable((string) config('homer.rabbitmq_url'))) {
            return response()->json(['status' => 'unavailable', 'component' => 'broker'], 503);
        }

        return response()->json(['status' => 'ready']);
    }

    private function brokerReachable(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        if (! function_exists('fsockopen')) {
            // The runtime does not expose raw sockets; do not turn readiness into a false alarm.
            return true;
        }

        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        $port = (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'amqps' ? 5671 : 5672));
        if ($host === '' || $port < 1) {
            return false;
        }

        $socket = @fsockopen($host, $port, $errno, $errstr, 1.0);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }
}
