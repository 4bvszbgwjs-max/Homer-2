<?php

use App\Notifications\DeliverSendings;
use App\Notifications\ExportJobs;
use App\Notifications\MessageIntake;
use App\Notifications\PrepareSendings;
use App\Notifications\PurgeExpired;
use App\Notifications\RabbitMq;
use App\Http\MetricsSnapshot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Schedule;

Artisan::command('homer:prepare {--limit=}', function (PrepareSendings $prepare): int {
    $limit = $this->option('limit');
    $limit = $limit === null
        ? (int) config('homer.prepare_batch', 1000)
        : filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    $this->info('Processed messages: '.$prepare->batch($limit));

    return 0;
})->purpose('Prepare sendings for a batch of new messages');

Artisan::command('homer:prepare-worker {--limit=} {--pause=1}', function (PrepareSendings $prepare): int {
    $limit = $this->option('limit');
    $limit = $limit === null
        ? (int) config('homer.prepare_batch', 1000)
        : filter_var($limit, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    $pause = filter_var($this->option('pause'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
    if ($limit === false || $pause === false) {
        $this->error('The batch limit must be between 1 and 1000 and the pause between 1 and 60 seconds.');

        return 1;
    }

    while (true) {
        if ($prepare->batch($limit) === 0) {
            sleep($pause);
        }
    }
})->purpose('Continuously prepare new messages (one worker per replica)');

Artisan::command('homer:exports {--limit=5}', function (ExportJobs $exports): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($limit === false) {
        $this->error('The export limit must be between 1 and 100.');

        return 1;
    }

    $cleaned = $exports->cleanup();
    $this->info('Removed expired exports: '.$cleaned);
    $this->info('Processed exports: '.$exports->batch($limit));

    return 0;
})->purpose('Process queued asynchronous exports');

Artisan::command('homer:consume {--once}', function (RabbitMq $rabbit, MessageIntake $intake): int {
    $url = config('homer.rabbitmq_url');
    $exchange = config('homer.rabbitmq_exchange');
    if (! filled($url) || ! filled($exchange)) {
        $this->error('Set RMQ_BROKER_URL and RMQ_CREATE_MESSAGE_EXCHANGE.');

        return 1;
    }

    try {
        $rabbit->consume($intake, $url, $exchange, $this->option('once'));
    } catch (\Throwable $error) {
        $this->error('RabbitMQ consumer stopped: '.$error::class);

        return 1;
    }

    return 0;
})->purpose('Consume incoming notifications from RabbitMQ');

Artisan::command('homer:deliver {--limit=100}', function (DeliverSendings $delivery): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    $this->info('Processed sendings: '.$delivery->batch($limit));

    return 0;
})->purpose('Send due notifications through their configured providers');

Artisan::command('homer:deliver-worker {--limit=0} {--pause=1}', function (DeliverSendings $delivery): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The worker limit must be between 0 and 1000.');

        return 1;
    }
    $limit = $limit === 0 ? (int) config('homer.deliver_batch', 100) : $limit;
    $pause = filter_var($this->option('pause'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
    if ($pause === false) {
        $this->error('The worker pause must be between 1 and 60 seconds.');

        return 1;
    }

    while (true) {
        if ($delivery->batch($limit) === 0) {
            sleep($pause);
        }
    }
})->purpose('Continuously deliver due notifications (one worker per replica)');

Schedule::command('homer:prepare')->everySecond()->runInBackground()->withoutOverlapping(15)->onOneServer();
Schedule::command('homer:deliver --limit='.(int) config('homer.deliver_batch'))->everySecond()->runInBackground()->withoutOverlapping(15)->onOneServer();
Schedule::command('homer:exports --limit=5')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('homer:metrics-snapshot')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::command('homer:prune-logs --days='.(int) config('homer.log_retention_days', 30))
    ->dailyAt('03:15')->withoutOverlapping(5)->onOneServer();
Schedule::command('homer:prune-runtime --days='.(int) config('homer.runtime_retention_days', 30))
    ->dailyAt('03:30')->withoutOverlapping(5)->onOneServer();

Artisan::command('homer:metrics-snapshot', function (MetricsSnapshot $snapshots): int {
    $snapshots->refresh();
    $this->info('Metrics snapshot updated.');

    return 0;
})->purpose('Refresh the cached Prometheus metrics snapshot');

Artisan::command('homer:purge-expired {--limit=1000} {--dry-run : Count eligible messages without deleting them}', function (PurgeExpired $purge): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('The batch limit must be between 1 and 1000.');

        return 1;
    }

    if ($this->option('dry-run')) {
        $this->info('Eligible messages in this batch: '.$purge->preview($limit));

        return 0;
    }

    $this->info('Purged messages: '.$purge->batch($limit));

    return 0;
})->purpose('Delete expired messages and their sendings');

if (config('homer.purge_expired')) {
    Schedule::command('homer:purge-expired')->everyMinute()->withoutOverlapping(5)->onOneServer();
}

Artisan::command('homer:prune-runtime {--days=30} {--dry-run : Count runtime rows without deleting them}', function (): int {
    $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
    if ($days === false) {
        $this->error('The retention period must be between 1 and 3650 days.');

        return 1;
    }
    $cutoff = now()->subDays($days);
    $tables = [
        'sessions' => DB::table('sessions')->where('last_activity', '<', $cutoff->timestamp),
        'cache' => DB::table('cache')->where('expiration', '<', now()->timestamp),
        'cache_locks' => DB::table('cache_locks')->where('expiration', '<', now()->timestamp),
    ];
    $counts = [];
    foreach ($tables as $name => $query) {
        $counts[$name] = Schema::hasTable($name) ? (clone $query)->count() : 0;
    }
    if ($this->option('dry-run')) {
        $this->info("sessions: {$counts['sessions']}, cache: {$counts['cache']}, cache_locks: {$counts['cache_locks']}");

        return 0;
    }
    $deleted = [];
    foreach ($tables as $name => $query) {
        $deleted[$name] = Schema::hasTable($name) ? $query->delete() : 0;
    }
    $this->info("Pruned sessions: {$deleted['sessions']}, cache: {$deleted['cache']}, cache_locks: {$deleted['cache_locks']}");

    return 0;
})->purpose('Delete expired sessions and cache rows');

Artisan::command('homer:prune-logs {--days=30} {--dry-run : Count entries without deleting them}', function (): int {
    $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
    if ($days === false) {
        $this->error('The retention period must be between 1 and 3650 days.');

        return 1;
    }

    $cutoff = now()->subDays($days);
    $events = DB::table('eventlog')->where('timestamp', '<', $cutoff);
    $audit = DB::table('admin_audit')->where('occurred_at', '<', $cutoff);
    if ($this->option('dry-run')) {
        $this->info('Event log entries: '.$events->count().', audit entries: '.$audit->count());

        return 0;
    }

    $this->info('Pruned event log entries: '.$events->delete().', audit entries: '.$audit->delete());

    return 0;
})->purpose('Delete event log and audit entries older than the retention period');

Artisan::command('signal:admin-create {login}', function (\App\Admin\AdminAccounts $accounts): int {
    $password = $this->secret('Пароль администратора');
    $confirmation = $this->secret('Повторите пароль');
    try {
        $accounts->save([
            'login' => $this->argument('login'), 'role' => 'admin', 'active' => true,
            'password' => $password, 'password_confirmation' => $confirmation,
        ], 'console');
    } catch (\Illuminate\Validation\ValidationException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $this->info('Учётная запись администратора создана.');

    return 0;
})->purpose('Create a personal administrator account');

Artisan::command('signal:api-client-create {name} {--scope=messages:read}', function (\App\Api\ApiClients $clients): int {
    $scopes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('scope')))));
    try {
        $token = $clients->create((string) $this->argument('name'), $scopes);
    } catch (\Illuminate\Validation\ValidationException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $this->info('API client created. Store this token now; it will not be shown again:');
    $this->line($token);

    return 0;
})->purpose('Create a scoped API client token');
