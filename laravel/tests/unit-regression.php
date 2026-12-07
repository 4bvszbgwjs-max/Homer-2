<?php

declare(strict_types=1);

/**
 * Dependency-free regression suite. It runs with a plain `php tests/unit-regression.php`
 * and never needs vendor/, PostgreSQL or RabbitMQ, so it can gate changes locally.
 */

$root = dirname(__DIR__);
$failures = 0;
$checks = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$name}\n";

        return;
    }
    $failures++;
    echo "  FAIL {$name}".($detail !== '' ? " ({$detail})" : '')."\n";
}

function skip(string $name): void
{
    echo "  skip {$name}\n";
}

echo "Test 1: PHP syntax of every project file\n";
if (! function_exists('exec')) {
    skip('php -l (exec is disabled)');
} else {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        if (str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
            continue;
        }
        $files[] = $file->getPathname();
    }
    $lintFailures = [];
    foreach ($files as $path) {
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $status);
        if ($status !== 0) {
            $lintFailures[] = $path;
        }
    }
    check('lint '.count($files).' PHP files', $lintFailures === [], implode(', ', $lintFailures));
}

echo "Test 2: pure delivery and metrics logic\n";
require $root.'/app/Notifications/DeliverSendings.php';
require $root.'/app/Http/MetricsController.php';

$delivery = new ReflectionClass(App\Notifications\DeliverSendings::class);
$deliveryObject = $delivery->newInstanceWithoutConstructor();
$retryDelay = $delivery->getMethod('retryDelay');
$retryDelay->setAccessible(true);

$bounds = [1 => [11, 19], 2 => [22, 38], 3 => [45, 75], 4 => [90, 150]];
$delays = [];
foreach ($bounds as $attempts => [$min, $max]) {
    $delay = (int) $retryDelay->invoke($deliveryObject, $attempts);
    $delays[$attempts] = $delay;
    check("retryDelay(attempt {$attempts}) in [{$min}, {$max}]", $delay >= $min && $delay <= $max, (string) $delay);
}
check('retry backoff grows with attempts', $delays[1] < $delays[2] && $delays[2] < $delays[3] && $delays[3] < $delays[4]);

$metrics = new ReflectionClass(App\Http\MetricsController::class);
$metricsObject = $metrics->newInstanceWithoutConstructor();
$labels = $metrics->getReflectionConstant('STATUSES')->getValue();
check('status 0 is NEW', ($labels[0] ?? null) === 'NEW');
check('status 2 is SENDING', ($labels[2] ?? null) === 'SENDING');
check('status 8 is READ', ($labels[8] ?? null) === 'READ');
check('no legacy QUEUED/ARCHIVED labels', ! in_array('QUEUED', $labels, true) && ! in_array('ARCHIVED', $labels, true));

$statusCounts = $metrics->getMethod('statusCounts');
$statusCounts->setAccessible(true);
$counts = $statusCounts->invoke($metricsObject, [0 => 3, 2 => 5]);
check('statusCounts maps codes and fills zeros', $counts['NEW'] === 3 && $counts['SENDING'] === 5 && $counts['READ'] === 0);

echo "Test 3: contract guards for the fixed defects\n";
$read = static fn (string $relative): string => (string) file_get_contents($root.'/'.$relative);

$records = $read('app/Notifications/NotificationRecords.php');
check('message delete cancels pending sendings', str_contains($records, "Resource::Sending->query()->where('message', \$id)->delete();"));
check('message delete still guards claimed sendings', str_contains($records, '$this->lockIdleSendingsForMessages($sendings);'));

$providers = $read('app/Notifications/Providers.php');
check('firebase token is cached', str_contains($providers, 'Cache::remember($this->firebaseCacheKey($account), 3300'));
check('firebase token request is split out', str_contains($providers, 'private function requestFirebaseToken('));
check('notices falls back to the sending destination', str_contains($providers, 'filled($message?->recipientId)'));

$bootstrap = $read('bootstrap/app.php');
check('security headers middleware is registered', str_contains($bootstrap, 'SecurityHeaders::class'));
check('security headers middleware exists', is_file($root.'/app/Http/SecurityHeaders.php'));

$phpstan = $read('phpstan.neon');
check('phpstan level is 8', str_contains($phpstan, 'level: 8'));

$homer = $read('config/homer.php');
check('response timezone is configurable', str_contains($homer, "'response_timezone'"));
check('delivery batch size is configurable', str_contains($homer, "'deliver_batch'"));
check('broker readiness is configurable', str_contains($homer, "'readiness_check_broker'"));
check('consumer reconnect limit is configurable', str_contains($homer, "'consumer_max_reconnects'"));
check('consumer prefetch is configurable', str_contains($homer, "'consumer_prefetch'"));

$security = $read('app/Http/SecurityHeaders.php');
check('security headers set a CSP', str_contains($security, 'Content-Security-Policy'));
check('security headers set permissions policy', str_contains($security, 'Permissions-Policy'));

$metrics = $read('app/Http/MetricsController.php');
check('metrics token is mandatory', str_contains($metrics, 'Monitoring token is not configured'));

$readiness = $read('app/Http/ReadinessController.php');
check('readiness checks the broker', str_contains($readiness, 'brokerReachable'));
check('readiness tolerates disabled sockets', str_contains($readiness, "function_exists('fsockopen')"));

$consumer = $read('app/Notifications/RabbitMq.php');
check('consumer reconnects with backoff', str_contains($consumer, 'RabbitMQ consumer reconnecting'));
check('consumer keeps a single-run path', str_contains($consumer, 'private function consumeOnce('));
check('consumer reconnects only on broker failures', str_contains($consumer, 'AMQPExceptionInterface|DeliveryFailure'));
check('outgoing broker connections expire when idle', str_contains($consumer, 'OUTGOING_IDLE_SECONDS'));
check('stale SMTP connections are recycled', str_contains($providers, 'SMTP_IDLE_SECONDS'));
check('HTTP 5xx is marked as a provider failure', str_contains($providers, 'providerFailure: $response->serverError()'));

$console = $read('routes/console.php');
check('log retention command exists', str_contains($console, 'homer:prune-logs'));
check('metrics snapshot command is scheduled', str_contains($console, 'homer:metrics-snapshot'));
check('runtime retention is scheduled', str_contains($console, 'homer:prune-runtime'));
check('dedicated delivery worker exists', str_contains($console, 'homer:deliver-worker'));
check('backup healthcheck is configured', str_contains((string) file_get_contents(__DIR__.'/../compose.yaml'), 'backup-health.sh'));
check('admin audit UI exposes filters', str_contains((string) file_get_contents(__DIR__.'/../resources/views/admin/panels.blade.php'), 'audit-actor'));

$directory = $read('app/Notifications/Directory.php');
check('scenario description is bounded', str_contains($directory, "'description' => 'nullable|string|max:5000'"));
check('recipient email is validated', str_contains($directory, "'email' => 'nullable|email|max:200'"));
check('recipient phone stays free-form', str_contains($directory, "'phone' => \$required.'|string|max:200'"));
check('channel configuration is validated', str_contains($directory, 'validateChannelConfiguration'));
check('directory tolerates legacy rules', str_contains($directory, "\$rule['isActive'] ?? false"));

check('firebase cache key includes project', str_contains($providers, 'homer:firebase-token:') && str_contains($providers, 'project_id'));

$resourceSource = $read('app/Notifications/Resource.php');
check('json serialization tolerates null and invalid legacy values', str_contains($resourceSource, 'private function decodeJson')
    && str_contains($resourceSource, 'Stored JSON field is invalid'));

$prepare = $read('app/Notifications/PrepareSendings.php');
check('missing scenario is reported', str_contains($prepare, "'scenario_missing'"));
check('prepare explains empty preparation', str_contains($prepare, 'missingReason'));
check('prepare tolerates legacy rules', str_contains($prepare, "\$rule['isActive'] ?? false"));
check('prepare quarantines invalid scenario JSON', str_contains($prepare, 'catch (JsonException)'));
check('prepare resolves the scenario before consent', strpos($prepare, '$scenario = $explicitScenario') !== false
    && strpos($prepare, '$scenario = $explicitScenario') < strpos($prepare, '$consentType ='));
check('prepare loads message content in bounded chunks', str_contains($prepare, 'MESSAGE_CHUNK')
    && str_contains($prepare, 'array_chunk($activeIds'));
check('prepare quarantines encrypted payload failures', str_contains($prepare, "'encrypted_payload'"));

$deliverySource = $read('app/Notifications/DeliverSendings.php');
check('delivery reuses the outer transaction', str_contains($deliverySource, 'DB::connection()->transactionLevel()'));
check('delivery renews active claims', str_contains($deliverySource, 'private function renewClaim')
    && str_contains($deliverySource, 'renewClaim($sending)'));
check('delivery counts provider failures against the breaker', str_contains($deliverySource, '$error->providerFailure'));
check('list filters are bounded', str_contains($read('app/Http/NotificationController.php'), "'string|max:200'"));
check('API pagination avoids an unconditional count', str_contains($read('app/Http/NotificationController.php'), 'simplePaginate')
    && str_contains($read('app/Http/NotificationController.php'), "'with_total'"));
check('message channels are bounded', str_contains($read('app/Notifications/MessageIntake.php'), "'channels' => 'array|list|max:50'"));
$resourceSource = $read('app/Notifications/Resource.php');
check('stored JSON is decoded defensively', str_contains($resourceSource, 'private function decodeJson')
    && str_contains($resourceSource, 'Stored JSON field is invalid'));
check('statuses are a backed enum', str_contains($read('app/Notifications/Status.php'), 'enum Status: int'));
check('firebase token cache is invalidated on 401', str_contains($providers, 'provider_http_401'));
check('HSTS is sent for secure requests', str_contains($read('app/Http/SecurityHeaders.php'), 'Strict-Transport-Security'));
check('backups are verified and checksummed', str_contains($read('scripts/backup-postgres.sh'), 'pg_restore --list'));
check('API mutations are audited', str_contains($read('app/Http/AuditApiMutation.php'), 'AdminAccounts::audit'));
check('API clients use hashed tokens', str_contains($read('app/Api/ApiClients.php'), "hash('sha256', \$token)"));
check('API clients enforce scopes', str_contains($read('app/Api/ApiClientIdentity.php'), 'allows(string $scope)'));
check('admin exports are audited', str_contains($read('app/Http/AdminController.php'), "AdminAccounts::audit(\$actor->login ?? 'admin', 'export'"));
check('trusted proxies are configured at request time', str_contains($read('bootstrap/app.php'), 'TrustedProxies::class')
    && ! str_contains($read('bootstrap/app.php'), "config('trustedproxy.proxies')"));
check('trusted proxy config exists', file_exists($root.'/config/trustedproxy.php'));

$compose = $read('compose.yaml');
check('compose forwards delivery batch', str_contains($compose, 'HOMER_DELIVER_BATCH'));
check('compose provides a scale delivery worker', str_contains($compose, 'homer:deliver-worker'));
check('compose forwards broker readiness', str_contains($compose, 'HOMER_READINESS_CHECK_BROKER'));
check('compose forwards session flags', str_contains($compose, 'SESSION_SECURE_COOKIE'));
check(
    'compose production example requires secure cookies',
    str_contains($read('.env.compose.example'), 'SESSION_SECURE_COOKIE=true'),
);

$indexes = $read('database/migrations/2026_01_14_000000_index_admin_search_and_retention.php');
check('search indexes use trigram', str_contains($indexes, 'gin_trgm_ops'));
check('audit retention index exists', str_contains($indexes, 'admin_audit_occurred_at_idx'));
check('claim partial index exists', str_contains($indexes, 'sendings_claim_idx'));
$indexMigrations = glob($root.'/database/migrations/*.php') ?: [];
$schemaQualifiedIndexes = [];
foreach ($indexMigrations as $migrationFile) {
    $sql = (string) file_get_contents($migrationFile);
    if (preg_match('/(?:CREATE|DROP) INDEX CONCURRENTLY(?: IF (?:NOT )?EXISTS)? public\./', $sql) === 1) {
        $schemaQualifiedIndexes[] = basename($migrationFile);
    }
}
check('concurrent index names are not schema-qualified', $schemaQualifiedIndexes === [], implode(', ', $schemaQualifiedIndexes));

$routing = $read('app/Notifications/ScenarioRouting.php');
check('routing tolerates legacy rules', str_contains($routing, "\$rule['isActive'] ?? false"));
check('routing skips non-array rules', str_contains($routing, '! is_array($rule)'));
check('routing rejects empty destination fields', str_contains($routing, "if (\$path === '' && \$field === '')"));
check('routing trims destinations', str_contains($routing, '$value = trim((string) $value);'));

$accounts = $read('app/Admin/AdminAccounts.php');
check('password hashing prefers argon2id', str_contains($accounts, 'PASSWORD_ARGON2ID'));
check('password hashing stores its result', str_contains($accounts, "\$data['password_hash'] = \$hash;"));
$intakeSource = $read('app/Notifications/MessageIntake.php');
$recordsSource = $read('app/Notifications/NotificationRecords.php');
check('nested writes keep savepoints', str_contains($directory, 'DB::transaction($persist)')
    && str_contains($intakeSource, 'DB::transaction($persist, 3)')
    && str_contains($recordsSource, 'DB::transaction($persist, 3)'));

check('admin confirm script guards the event target', str_contains($read('public/admin.js'), 'typeof form.getAttribute'));

// Repo-root files are absent when the suite runs inside the laravel Docker build context.
$repoRoot = dirname($root);
$gitattributes = $repoRoot.'/.gitattributes';
if (is_file($gitattributes)) {
    check('gitattributes pin shell scripts to LF', str_contains((string) file_get_contents($gitattributes), '*.sh text eol=lf'));
} else {
    skip('gitattributes (not part of the laravel build context)');
}

$workflowPath = $repoRoot.'/.github/workflows/laravel.yml';
if (is_file($workflowPath)) {
    $workflow = (string) file_get_contents($workflowPath);
    check('ci runs the regression suite', str_contains($workflow, 'tests/unit-regression.php'));
    check('ci compiles blade views', str_contains($workflow, 'artisan view:cache'));
    check('ci validates the composer manifest', str_contains($workflow, 'validate --no-check-publish'));
} else {
    skip('ci workflow (not part of the laravel build context)');
}
check('local verify script exists', is_file($root.'/scripts/verify.sh'));

$adminController = $read('app/Http/AdminController.php');
check('large admin lists use simple pagination', str_contains($adminController, 'simplePaginate(25)'));
check('admin search escapes LIKE wildcards', str_contains($adminController, 'addcslashes'));

$jsonPayload = $read('app/Http/JsonPayload.php');
check('empty JSON arrays are rejected as objects', str_contains($jsonPayload, 'if ($items === [])'));
$notificationController = $read('app/Http/NotificationController.php');
check('provider callbacks require a status', ! str_contains($notificationController, '?? Status::Delivered->value'));
$trustedProxies = $read('app/Http/TrustedProxies.php');
check('trusted proxies include forwarded proto', str_contains($trustedProxies, 'HEADER_X_FORWARDED_PROTO'));
$openapi = $read('app/Http/OpenApiController.php');
check('openapi paths have no trailing slash', ! str_contains($openapi, "'/ping/'")
    && ! str_contains($openapi, "'/api/v1/sending/status/'"));

$adminView = $read('resources/views/admin.blade.php');
check('pagination tolerates a simple paginator', str_contains($adminView, "method_exists(\$rows, 'lastPage')"));
check('delete confirmation uses a data attribute', str_contains($adminView, 'data-confirm='));
check('no inline submit handler remains', ! str_contains($adminView, 'onsubmit='));
check('admin script is external', is_file($root.'/public/admin.js'));
check('CSP forbids inline scripts', ! str_contains($security, "script-src 'self' 'unsafe-inline'"));

$delivery = $read('app/Notifications/DeliverSendings.php');
check('stale batch is committed once', str_contains($delivery, 'One commit for the whole stale batch'));

check('metrics channel breakdown is configurable', str_contains($homer, "'metrics_channel_breakdown'"));
check('backup script exists', is_file($root.'/scripts/backup-postgres.sh'));
check('compose runs the backup service', str_contains($compose, 'backup-postgres.sh'));
check('scheduled workers are single-server', substr_count($console, '->onOneServer()') >= 3);
check('prepare sendings limit is configurable', str_contains($homer, "'prepare_sendings_limit'"));
check('compose forwards prepare sendings limit', str_contains($compose, 'HOMER_PREPARE_SENDINGS_LIMIT'));

echo "Test 4: security and payload guards\n";
$load = static function (string $relative) use ($root): bool {
    $path = $root.'/'.$relative;
    if (! is_file($path)) {
        return false;
    }
    require_once $path;

    return true;
};

$providerUrl = $load('app/Notifications/DeliveryFailure.php')
    && $load('app/Notifications/ProviderUrl.php')
    && method_exists(App\Notifications\ProviderUrl::class, 'assertSecure');
check('provider URL guard exists', $providerUrl);
if ($providerUrl) {
    $httpRejected = false;
    try {
        App\Notifications\ProviderUrl::assertSecure('http://public.provider.invalid/');
    } catch (App\Notifications\DeliveryFailure $error) {
        $httpRejected = $error->getMessage() === 'insecure_provider_url';
    }
    check('HTTP provider URL is rejected', $httpRejected);

    $httpsAccepted = true;
    try {
        App\Notifications\ProviderUrl::assertSecure('https://public.provider.invalid/');
    } catch (App\Notifications\DeliveryFailure) {
        $httpsAccepted = false;
    }
    check('HTTPS provider URL is accepted', $httpsAccepted);
}

$messagePayload = $load('app/Notifications/InvalidMessagePayload.php')
    && $load('app/Notifications/MessagePayload.php')
    && method_exists(App\Notifications\MessagePayload::class, 'channels')
    && method_exists(App\Notifications\MessagePayload::class, 'metadata');
check('message payload guard exists', $messagePayload);
if ($messagePayload) {
    check('channel list payload is accepted', App\Notifications\MessagePayload::channels('["sms","email"]') === ['sms', 'email']);
    check('metadata object payload is accepted', App\Notifications\MessagePayload::metadata('{"campaignId":42}') === ['campaignId' => 42]);

    $objectChannelsRejected = false;
    try {
        App\Notifications\MessagePayload::channels('{"sms":true}');
    } catch (App\Notifications\InvalidMessagePayload $error) {
        $objectChannelsRejected = $error->field === 'channels';
    }
    check('non-list channels are rejected', $objectChannelsRejected);

    $scalarMetadataRejected = false;
    try {
        App\Notifications\MessagePayload::metadata('"text"');
    } catch (App\Notifications\InvalidMessagePayload $error) {
        $scalarMetadataRejected = $error->field === 'metadata';
    }
    check('non-object metadata is rejected', $scalarMetadataRejected);
}

$securityPolicy = $load('app/Admin/SecurityPolicy.php')
    && method_exists(App\Admin\SecurityPolicy::class, 'legacyAdminAllowed')
    && method_exists(App\Admin\SecurityPolicy::class, 'secureSessionCookie');
check('security policy exists', $securityPolicy);
if ($securityPolicy) {
    check('legacy admin is denied in production', ! App\Admin\SecurityPolicy::legacyAdminAllowed('production', false));
    check('legacy admin cannot be enabled in production', ! App\Admin\SecurityPolicy::legacyAdminAllowed('production', true));
    check('legacy admin remains available locally', App\Admin\SecurityPolicy::legacyAdminAllowed('local', false));
    check('secure cookie defaults on in production', App\Admin\SecurityPolicy::secureSessionCookie(null, 'production'));
    check('explicit insecure cookie is preserved', ! App\Admin\SecurityPolicy::secureSessionCookie(false, 'production'));
    check('secure cookie stays off locally', ! App\Admin\SecurityPolicy::secureSessionCookie(null, 'local'));
}

$callbackStatus = $load('app/Notifications/Status.php')
    && $load('app/Http/CallbackStatus.php')
    && method_exists(App\Http\CallbackStatus::class, 'map');
check('callback status map exists', $callbackStatus);
if ($callbackStatus) {
    check('legacy sending callback maps to sent', App\Http\CallbackStatus::map('sending') === 3);
    check('unknown callback status is rejected', App\Http\CallbackStatus::map('bogus') === null);
}

echo "Test 5: retry and persistence guards\n";
$retryAfter = $load('app/Notifications/ProviderRetryAfter.php')
    && method_exists(App\Notifications\ProviderRetryAfter::class, 'seconds');
check('provider retry-after parser exists', $retryAfter);
if ($retryAfter) {
    check('numeric Retry-After is parsed', App\Notifications\ProviderRetryAfter::seconds('120') === 120);
    check('Retry-After is capped at one hour', App\Notifications\ProviderRetryAfter::seconds('99999') === 3600);
    check('HTTP-date Retry-After is parsed', App\Notifications\ProviderRetryAfter::seconds(
        gmdate('D, d M Y H:i:s \G\M\T', 1_700_000_060),
        1_700_000_000,
    ) === 60);
    check('invalid Retry-After is ignored', App\Notifications\ProviderRetryAfter::seconds('not-a-date') === null);
}

$integrityMigration = $root.'/database/migrations/2026_01_15_000000_add_data_integrity_constraints.php';
check('data integrity migration exists', is_file($integrityMigration));
if (is_file($integrityMigration)) {
    $integrity = (string) file_get_contents($integrityMigration);
    check('message status check exists', str_contains($integrity, 'messages_status_check'));
    check('sending status check exists', str_contains($integrity, 'sendings_status_check'));
    check('default scenario uniqueness exists', str_contains($integrity, 'scenarios_default_message_type_idx'));
}

echo "Test 6: callback signature and replay guards\n";
$callbackSignature = $load('app/Http/CallbackSignature.php')
    && method_exists(App\Http\CallbackSignature::class, 'expected')
    && method_exists(App\Http\CallbackSignature::class, 'verify');
check('callback signature helper exists', $callbackSignature);
if ($callbackSignature) {
    $timestamp = '1700000000';
    $body = '{"items":[]}';
    $signature = App\Http\CallbackSignature::expected('fixture-secret', $timestamp, $body);
    check('signature is HMAC-SHA256', str_starts_with($signature, 'sha256='));
    check('valid signature is accepted', App\Http\CallbackSignature::verify(
        'fixture-secret', $timestamp, $body, $signature, 1_700_000_010,
    ));
    check('tampered body is rejected', ! App\Http\CallbackSignature::verify(
        'fixture-secret', $timestamp, $body.'x', $signature, 1_700_000_010,
    ));
    check('stale timestamp is rejected', ! App\Http\CallbackSignature::verify(
        'fixture-secret', $timestamp, $body, $signature, 1_700_000_400,
    ));
}

echo "\n".($failures === 0 ? "PASS" : "FAIL").": {$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
