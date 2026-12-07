<?php

declare(strict_types=1);

/**
 * Synthetic data seeder for Autorus Signal.
 *
 * Usage:
 *   php scripts/seed-synthetic.php --host=127.0.0.1 --port=5432 \
 *       --database=homer --user=homer --password=secret \
 *       --app-key=base64:...
 *
 * Values fall back to .env (DB_* and APP_KEY). Existing synthetic-* rows
 * are removed before inserting, so the script can be run repeatedly.
 */

$root = dirname(__DIR__);
$options = parseOptions($argv);

if (isset($options['help'])) {
    usage();
    exit(0);
}

$env = readEnv($root.'/.env');
$host = setting($options, $env, 'host', 'DB_HOST', '127.0.0.1');
$port = setting($options, $env, 'port', 'DB_PORT', '5432');
$database = setting($options, $env, 'database', 'DB_DATABASE', 'homer');
$user = setting($options, $env, 'user', 'DB_USERNAME', 'homer');
$password = setting($options, $env, 'password', 'DB_PASSWORD', '');
$sslmode = setting($options, $env, 'sslmode', 'DB_SSLMODE', '');
$appKey = setting($options, $env, 'app-key', 'APP_KEY', '');
$environment = strtolower(setting($options, $env, 'environment', 'APP_ENV', 'local'));
$adminPassword = setting($options, $env, 'admin-password', 'SYNTHETIC_ADMIN_PASSWORD', '');

if ($environment === 'production') {
    fwrite(STDERR, "Refusing to seed synthetic data into a production environment.\n");
    exit(1);
}

if ($appKey === '') {
    fwrite(STDERR, "APP_KEY is required to encrypt synthetic channel settings.\n");
    fwrite(STDERR, "Set APP_KEY in .env or pass --app-key=base64:...\n");
    exit(1);
}

if ($adminPassword === '') {
    fwrite(STDERR, "Set --admin-password=... or SYNTHETIC_ADMIN_PASSWORD. No default password is provided.\n");
    exit(1);
}
if (strlen($adminPassword) < 12) {
    fwrite(STDERR, "The synthetic administrator password must be at least 12 characters.\n");
    exit(1);
}

try {
    $key = decodeKey($appKey);
    $dsn = "pgsql:host=$host;port=$port;dbname=$database;connect_timeout=5";
    if ($sslmode !== '') {
        $dsn .= ";sslmode=$sslmode";
    }
    $pdo = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $error) {
    fwrite(STDERR, 'Database connection failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}

try {
    requireSchema($pdo);
    $pdo->beginTransaction();
    cleanup($pdo, $key);

    $channels = seedChannels($pdo, $key);
    $recipients = seedRecipients($pdo, 40, $key);
    $scenarios = seedScenarios($pdo, $channels);
    $messages = seedMessages($pdo, $recipients, $scenarios, 80, $key);
    $sendings = seedSendings($pdo, $messages, $recipients, $key);
    seedEventLog($pdo, $messages, $sendings);
    seedAdmin($pdo, $adminPassword);

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Synthetic seed failed: '.$error->getMessage().PHP_EOL);
    exit(1);
}

printf(
    "Synthetic data ready: %d channels, %d recipients, %d scenarios, %d messages, %d sendings, %d events.\n",
    count($channels),
    count($recipients),
    count($scenarios),
    count($messages),
    count($sendings),
    30,
);
printf("Admin login: synthetic-admin (password supplied at runtime; it is not printed).\n");

function usage(): void
{
    fwrite(STDOUT, <<<'TEXT'
Usage: php scripts/seed-synthetic.php [options]

Options:
  --host=HOST            PostgreSQL host (default: DB_HOST or 127.0.0.1)
  --port=PORT            PostgreSQL port (default: DB_PORT or 5432)
  --database=NAME        Database (default: DB_DATABASE or homer)
  --user=USER            Database user (default: DB_USERNAME or homer)
  --password=PASSWORD    Database password (default: DB_PASSWORD)
  --sslmode=MODE         PostgreSQL sslmode (default: DB_SSLMODE)
  --app-key=KEY          Laravel APP_KEY, base64:... (default: APP_KEY)
  --environment=ENV      Refuse production (default: APP_ENV or local)
  --admin-password=PASS  Required synthetic-admin password (12+ characters)
  --help                 Show this help

Reads .env in the Laravel root when present. The script is repeatable:
it deletes only synthetic-* rows before inserting new ones.
TEXT
    );
}

function parseOptions(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if (! str_starts_with($argument, '--')) {
            continue;
        }
        [$name, $value] = array_pad(explode('=', substr($argument, 2), 2), 2, null);
        $options[$name] = $value ?? true;
    }

    return $options;
}

function readEnv(string $path): array
{
    if (! is_file($path)) {
        return [];
    }
    $values = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$name, $value] = explode('=', $line, 2);
        $value = trim($value);
        if (strlen($value) >= 2 && (
            ($value[0] === '"' && str_ends_with($value, '"'))
            || ($value[0] === "'" && str_ends_with($value, "'"))
        )) {
            $value = substr($value, 1, -1);
        }
        $values[trim($name)] = $value;
    }

    return $values;
}

function setting(array $options, array $env, string $option, string $envName, string $default): string
{
    $value = $options[$option] ?? $env[$envName] ?? getenv($envName);

    return is_string($value) && $value !== '' ? $value : $default;
}

function decodeKey(string $appKey): string
{
    $key = str_starts_with($appKey, 'base64:')
        ? base64_decode(substr($appKey, 7), true)
        : $appKey;
    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('APP_KEY must decode to exactly 32 bytes (use base64:...).');
    }

    return $key;
}

function encryptLaravel(string $plaintext, string $key): string
{
    $iv = random_bytes(16);
    $value = openssl_encrypt($plaintext, 'AES-256-CBC', $key, 0, $iv);
    if ($value === false) {
        throw new RuntimeException('Unable to encrypt channel configuration.');
    }
    $mac = hash_hmac('sha256', $iv.$value, $key);

    return base64_encode(json_encode([
        'iv' => base64_encode($iv),
        'value' => $value,
        'mac' => $mac,
        'tag' => '',
    ], JSON_THROW_ON_ERROR));
}

function encryptSensitive(string $plaintext, string $key): string
{
    return 'enc:v1:'.encryptLaravel($plaintext, $key);
}

function encryptDeterministic(string $plaintext, string $key): string
{
    $derived = hash_hmac('sha256', 'homer:sensitive-data:v1', $key, true);
    $iv = substr(hash_hmac('sha256', 'iv|'.$plaintext, $derived, true), 0, 12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $plaintext,
        'aes-256-gcm',
        $derived,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        '',
        16,
    );
    if ($ciphertext === false) {
        throw new RuntimeException('Unable to encrypt synthetic sensitive data.');
    }

    return 'encd:v1:'.base64_encode($iv.$tag.$ciphertext);
}

function requireSchema(PDO $pdo): void
{
    $required = ['channels', 'recipients', 'scenarios', 'messages', 'sendings', 'eventlog', 'admin_accounts', 'admin_audit'];
    foreach ($required as $table) {
        $statement = $pdo->prepare('SELECT to_regclass(?)');
        $statement->execute(['public.'.$table]);
        if ($statement->fetchColumn() === null) {
            throw new RuntimeException("Table $table is missing. Run php artisan migrate first.");
        }
    }
}

function cleanup(PDO $pdo, string $key): void
{
    $pdo->exec("DELETE FROM sendings WHERE message IN (SELECT id FROM messages WHERE \"eventId\" LIKE 'synthetic.%')");
    $pdo->exec("DELETE FROM messages WHERE \"eventId\" LIKE 'synthetic.%'");
    $pdo->exec("DELETE FROM eventlog WHERE initiator = 'synthetic-seed' OR tracing LIKE 'synthetic:%'");
    $pdo->exec("DELETE FROM admin_audit WHERE actor = 'synthetic-seed'");
    $pdo->exec("DELETE FROM admin_accounts WHERE login = 'synthetic-admin'");
    $pdo->exec("DELETE FROM scenarios WHERE uuid IN ('11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333')");
    $deleteRecipient = $pdo->prepare('DELETE FROM recipients WHERE phone = ? OR phone = ?');
    for ($i = 1; $i <= 40; $i++) {
        $phone = sprintf('synthetic-7000000%04d', $i);
        $deleteRecipient->execute([$phone, encryptDeterministic($phone, $key)]);
    }
    $pdo->exec("DELETE FROM channels WHERE code LIKE 'synthetic-%'");
}

function seedChannels(PDO $pdo, string $key): array
{
    $definitions = [
        'synthetic-notices' => ['Synthetic Notices', 'notices', ['url' => 'https://example.invalid/notices', 'token' => 'synthetic-token']],
        'synthetic-sms' => ['Synthetic SMS', 'smsIdgtl', ['url' => 'https://example.invalid/sms', 'token' => 'synthetic-token']],
        'synthetic-email' => ['Synthetic Email', 'builtinEmail', ['server' => 'smtp.example.invalid', 'port' => 587, 'email' => 'synthetic@example.invalid']],
        'synthetic-telegram' => ['Synthetic Telegram', 'telegram', ['token' => '123456789:AAH-synthetic-telegram-token']],
        'synthetic-push' => ['Synthetic Push', 'pushFirebase', ['url' => 'https://example.invalid/push']],
    ];
    $codes = [];
    foreach ($definitions as $code => [$name, $sender, $config]) {
        insert($pdo, 'channels', [
            'code' => $code,
            'id' => 0,
            'name' => $name,
            'sender' => $sender,
            'config' => encryptLaravel(json($config), $key),
            'createdAt' => at(-86400),
            'updatedAt' => at(0),
            'isDeleted' => false,
        ]);
        $codes[] = $code;
    }

    return $codes;
}

function seedRecipients(PDO $pdo, int $count, string $key): array
{
    $recipients = [];
    for ($i = 1; $i <= $count; $i++) {
        $phone = sprintf('synthetic-7000000%04d', $i);
        $email = sprintf('synthetic%02d@example.invalid', $i);
        $token = sprintf('synthetic-firebase-token-%02d', $i);
        $chatId = sprintf('-1000000000%02d', $i);
        $id = insert($pdo, 'recipients', [
            'phone' => encryptDeterministic($phone, $key),
            'name' => encryptDeterministic(sprintf('Synthetic Recipient %02d', $i), $key),
            'email' => encryptDeterministic($email, $key),
            'applicationFirebaseToken' => encryptSensitive($token, $key),
            'isSubscribe' => $i % 5 !== 0,
            'isConfirmed' => $i % 3 !== 0,
            'isPhoneConfirmed' => $i % 4 !== 0,
            'telegramChatId' => encryptSensitive($chatId, $key),
            'createdAt' => at(-86400 + $i * 60),
            'updatedAt' => at(0),
            'isDeleted' => false,
        ], true);
        $recipients[] = [
            'id' => $id,
            'phone' => $phone,
            'email' => $email,
            'telegramChatId' => $chatId,
            'applicationFirebaseToken' => $token,
        ];
    }

    return $recipients;
}

function seedScenarios(PDO $pdo, array $channels): array
{
    $uuids = [
        '11111111-1111-4111-8111-111111111111',
        '22222222-2222-4222-8222-222222222222',
        '33333333-3333-4333-8333-333333333333',
    ];
    $first = [
        ['channel' => 'synthetic-email', 'isActive' => true, 'destinationField' => 'email', 'contentField' => 'htmlContent', 'destinationFieldPath' => null, 'fieldsConditions' => ['notNone' => ['email']]],
        ['channel' => 'synthetic-sms', 'isActive' => true, 'destinationField' => 'phone', 'contentField' => 'shortContent', 'destinationFieldPath' => null, 'fieldsConditions' => ['notNone' => ['phone']]],
    ];
    $every = [
        ['channel' => 'synthetic-telegram', 'isActive' => true, 'destinationField' => 'telegramChatId', 'contentField' => 'shortContent', 'destinationFieldPath' => null, 'fieldsConditions' => ['notNone' => ['telegramChatId']]],
    ];
    $scenarios = [];
    foreach ($uuids as $type => $uuid) {
        insert($pdo, 'scenarios', [
            'uuid' => $uuid,
            'title' => 'Synthetic scenario type '.$type,
            'description' => 'Synthetic scenario generated for local testing.',
            'messageType' => $type,
            'channelsFirstOf' => json($first),
            'channelsEveryOf' => json($every),
            'byDefault' => true,
            'createdAt' => at(-86400),
            'updatedAt' => at(0),
            'isDeleted' => false,
        ]);
        $scenarios[$type] = ['uuid' => $uuid];
    }

    return $scenarios;
}

function seedMessages(PDO $pdo, array $recipients, array $scenarios, int $count, string $key): array
{
    $messages = [];
    for ($i = 1; $i <= $count; $i++) {
        $type = $i % 3;
        $status = $i % 9;
        $recipient = $recipients[($i - 1) % count($recipients)];
        $expired = $status === 6;
        $messageUuid = uuid4();
        $id = insert($pdo, 'messages', [
            'uuid' => $messageUuid,
            'eventId' => sprintf('synthetic.msg.%04d', $i),
            'expire' => $expired ? at(-3600) : at(7 * 86400),
            'mustBeSend' => $status >= 2 ? at(-3600) : at(3600),
            'subject' => encryptDeterministic(sprintf('Synthetic notification %03d', $i), $key),
            'recipientId' => encryptDeterministic($recipient['phone'], $key),
            'content' => encryptSensitive(sprintf('Synthetic message body %03d for local testing.', $i), $key),
            'shortContent' => encryptSensitive(sprintf('Synthetic #%03d', $i), $key),
            'htmlContent' => encryptSensitive(sprintf('<p>Synthetic message body %03d.</p>', $i), $key),
            'status' => $status,
            'type' => $type,
            'channels' => json(['synthetic-email', 'synthetic-sms', 'synthetic-telegram']),
            'tags' => encryptSensitive(json(['synthetic', 'demo']), $key),
            'metadata' => encryptSensitive(json(['seed' => 'synthetic', 'campaignId' => $i]), $key),
            'scenario_id' => $i % 4 === 0 ? null : $scenarios[$type]['uuid'],
            'createdAt' => at(-86400 + $i * 60),
            'updatedAt' => at(0),
            'isDeleted' => false,
        ], true);
        $messages[] = [
            'id' => $id,
            'uuid' => $messageUuid,
            'status' => $status,
            'recipient' => $recipient,
            'subject' => sprintf('Synthetic notification %03d', $i),
            'content' => sprintf('Synthetic message body %03d for local testing.', $i),
            'expire' => $expired ? at(-3600) : at(7 * 86400),
            'mustBeSend' => $status >= 2 ? at(-3600) : at(3600),
        ];
    }

    return $messages;
}

function seedSendings(PDO $pdo, array $messages, array $recipients, string $key): array
{
    $sendings = [];
    foreach ($messages as $index => $message) {
        if ($message['status'] === 0) {
            continue;
        }
        foreach (['synthetic-email', 'synthetic-sms', 'synthetic-telegram'] as $position => $channel) {
            if (($index + $position) % 4 === 0) {
                continue;
            }
            $status = $message['status'];
            if ($status === 1) {
                $status = $position === 0 ? 0 : 1;
            }
            $attempts = in_array($status, [2, 3, 7, 8], true) ? 1 : (in_array($status, [4, 5, 6], true) ? 2 : 0);
            $recipient = $message['recipient'];
            $destination = match ($channel) {
                'synthetic-email' => $recipient['email'],
                'synthetic-telegram' => $recipient['telegramChatId'],
                default => $recipient['phone'],
            };
            $id = insert($pdo, 'sendings', [
                'uuid' => $status >= 3 ? uuid4() : '',
                'expire' => $message['expire'],
                'mustBeSend' => $message['mustBeSend'],
                'subject' => encryptDeterministic($message['subject'], $key),
                'content' => encryptSensitive($message['content'], $key),
                'destination' => encryptDeterministic($destination, $key),
                'channel' => $channel,
                'status' => $status,
                'message' => $message['id'],
                'attempts' => $attempts,
                'retryAt' => $status === 1 ? at(300) : null,
                'claimedAt' => $status === 2 ? at(-120) : null,
                'deliveryError' => match ($status) {
                    4 => 'provider_http_400',
                    5 => 'delivery_outcome_unknown',
                    6 => 'expired',
                    default => null,
                },
                'createdAt' => $message['mustBeSend'],
                'updatedAt' => at(0),
                'isDeleted' => false,
            ], true);
            $sendings[] = ['id' => $id, 'message' => $message['id'], 'status' => $status];
        }
    }

    return $sendings;
}

function seedEventLog(PDO $pdo, array $messages, array $sendings): void
{
    for ($i = 0; $i < 30; $i++) {
        $sending = $sendings[$i % max(1, count($sendings))] ?? null;
        $message = $messages[$i % count($messages)];
        insert($pdo, 'eventlog', [
            'initiator' => 'synthetic-seed',
            'timestamp' => at(-$i * 60),
            'level' => $i % 3 === 0 ? 40 : ($i % 3 === 1 ? 30 : 20),
            'event' => match ($i % 3) {
                0 => 'synthetic_delivery_failed',
                1 => 'synthetic_delivery_retry',
                default => 'synthetic_seed',
            },
            'tracing' => $sending === null ? 'synthetic:message:'.$message['id'] : 'synthetic:sending:'.$sending['id'],
        ]);
    }
}

function seedAdmin(PDO $pdo, string $password): void
{
    insert($pdo, 'admin_accounts', [
        'login' => 'synthetic-admin',
        'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
        'role' => 'admin',
        'active' => true,
        'session_version' => uuid4(),
    ]);
    insert($pdo, 'admin_audit', [
        'occurred_at' => at(0),
        'actor' => 'synthetic-seed',
        'actor_id' => null,
        'action' => 'create',
        'resource' => 'synthetic',
        'reference' => 'seed',
        'record_count' => null,
    ]);
}

function insert(PDO $pdo, string $table, array $row, bool $returnId = false): int
{
    $columns = array_keys($row);
    $sql = 'INSERT INTO "'.$table.'" ('.implode(', ', array_map(static fn (string $column): string => '"'.$column.'"', $columns)).')'
        .' VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')'
        .($returnId ? ' RETURNING id' : '');
    $statement = $pdo->prepare($sql);
    $position = 1;
    foreach ($row as $value) {
        $type = match (true) {
            $value === null => PDO::PARAM_NULL,
            is_bool($value) => PDO::PARAM_BOOL,
            is_int($value) => PDO::PARAM_INT,
            default => PDO::PARAM_STR,
        };
        $statement->bindValue($position++, $value, $type);
    }
    $statement->execute();

    return $returnId ? (int) $statement->fetchColumn() : 0;
}

function json(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function at(int $seconds): string
{
    return (new DateTimeImmutable())->modify(sprintf('%+d seconds', $seconds))->format('Y-m-d H:i:sP');
}

function uuid4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}
