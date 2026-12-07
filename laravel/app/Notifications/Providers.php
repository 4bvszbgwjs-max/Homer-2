<?php

declare(strict_types=1);

namespace App\Notifications;

use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Throwable;

final class Providers
{
    private const SMTP_IDLE_SECONDS = 30;

    /** @var \WeakMap<object, object> */
    private \WeakMap $plainMessages;

    /** @var array<string, EsmtpTransport> */
    private array $smtpTransports = [];

    /** @var array<string, float> */
    private array $smtpLastUsed = [];

    public function __construct(
        private readonly RabbitMq $rabbit,
        private readonly ProviderHttpEndpoint $endpoint,
        private readonly ProviderDns $dns,
    ) {
        $this->plainMessages = new \WeakMap;
    }

    public function send(string $sender, array $config, object $sending, ?object $message): string
    {
        $sending = SensitiveData::decryptSending(clone $sending);
        $message = $message === null
            ? null
            : ($this->plainMessages[$message] ??= SensitiveData::decryptMessage(clone $message));
        $sendingFields = get_object_vars($sending);
        $sendingFields['subject'] = ProviderDestination::subject((string) ($sendingFields['subject'] ?? ''));
        $sending = (object) $sendingFields;
        $config['idempotencyKey'] = $sending->idempotencyKey ?? null;
        $fallback = (string) Str::uuid();
        $id = match ($sender) {
            'notices' => $this->notices($config, $sending, $message, $fallback),
            'builtinEmail' => $this->smtp($config, $sending, $fallback),
            'telegram' => $this->telegram($config, $sending),
            'smsIdgtl' => $this->sms($config, $sending, $fallback),
            'emailRetailRocket' => $this->retailRocket($config, $sending, $message, $fallback),
            'pushFirebase' => $this->firebase($config, $sending, $fallback),
            default => throw new DeliveryFailure('unsupported_sender'),
        };

        if ((! is_int($id) && ! is_string($id)) || $id === '' || strlen((string) $id) > 200 || str_contains((string) $id, "\0")) {
            throw new DeliveryFailure('invalid_provider_id', uncertain: true);
        }

        return (string) $id;
    }

    private function notices(array $config, object $sending, ?object $message, string $fallback): string
    {
        $perSending = filter_var($config['useSendingUuid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $id = $perSending
            ? Uuid::uuid5(Uuid::NAMESPACE_URL, 'autorus-signal/sending/'.$sending->id.':'.$sending->createdAt)->toString()
            : ($message->uuid ?? $fallback);
        $payload = [[
            'uuid' => $id,
            ...($perSending && $message !== null ? ['messageUuid' => $message->uuid] : []),
            'subject' => $sending->subject,
            'content' => $sending->content,
            'recipientId' => filled($message?->recipientId) ? $message->recipientId : $sending->destination,
            ...($message ? [
                'type' => $message->type,
                'tags' => json_decode($message->tags, flags: JSON_THROW_ON_ERROR),
                'metadata' => json_decode($message->metadata, flags: JSON_THROW_ON_ERROR),
            ] : []),
        ]];

        $url = $this->required($config, 'url');
        if (in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['amqp', 'amqps'], true)) {
            $this->rabbit->publish($url, $this->required($config, 'exchange'), $config['routingKey'] ?? $config['routing_key'] ?? '', $payload, $id);
        } else {
            $this->http($config, $url, $payload, 'post');
        }

        return $id;
    }

    private function smtp(array $config, object $sending, string $id): string
    {
        $implicitTls = filter_var($config['ssl'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $host = strtolower(rtrim($this->required($config, 'server'), '.'));
        $port = filter_var($config['port'] ?? ($implicitTls ? 465 : 587), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            throw new DeliveryFailure('invalid_smtp_port');
        }

        $relays = config('homer.provider_smtp_relays');
        $relay = $host.':'.$port;
        if (! array_key_exists($relay, $relays)) {
            throw new DeliveryFailure('smtp_relay_not_allowed');
        }
        $transportKey = hash('sha256', implode("\0", [
            $host,
            (string) $port,
            $implicitTls ? 'tls' : 'starttls',
            (string) ($config['user'] ?? ''),
            (string) ($config['password'] ?? ''),
        ]));
        $transport = $this->smtpTransports[$transportKey] ?? null;
        if ($transport !== null
            && microtime(true) - ($this->smtpLastUsed[$transportKey] ?? 0.0) > self::SMTP_IDLE_SECONDS) {
            // Do not reuse a connection that may have been closed by the SMTP
            // server while the worker was idle.
            try {
                $transport->stop();
            } catch (Throwable) {
                // The connection is already unusable and will be replaced.
            }
            unset($this->smtpTransports[$transportKey], $this->smtpLastUsed[$transportKey]);
            $transport = null;
        }
        if ($transport === null) {
            $addresses = $this->dns->addresses($host, $relays[$relay]);
            $transport = new EsmtpTransport(reset($addresses), $port, $implicitTls);
            $transport->setRequireTls(true);
            // Probe an idle connection before sending; the transport also
            // reconnects automatically when NOOP detects a closed socket.
            $transport->setPingThreshold(self::SMTP_IDLE_SECONDS);
            $stream = $transport->getStream();
            if ($stream instanceof SocketStream) {
                $stream->setTimeout(10);
                $stream->setStreamOptions(['ssl' => [
                    'peer_name' => $host,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'SNI_enabled' => true,
                ]]);
            }
            if (! empty($config['user'])) {
                $transport->setUsername($config['user']);
                $transport->setPassword($this->required($config, 'password'));
            }

            // Only try another checked address before any message data has been sent.
            foreach ($addresses as $index => $address) {
                $stream = $transport->getStream();
                if ($stream instanceof SocketStream) {
                    $stream->setHost($address);
                }
                try {
                    $transport->start();
                    break;
                } catch (TransportExceptionInterface $failure) {
                    if ($index === array_key_last($addresses)) {
                        throw $failure;
                    }
                }
            }
            $this->smtpTransports[$transportKey] = $transport;
        }

        $email = (new Email)
            ->from(ProviderDestination::email($this->required($config, 'email')))
            ->to(ProviderDestination::email((string) $sending->destination))
            ->subject(ProviderDestination::subject((string) $sending->subject))
            ->text($sending->content ?? '')
            ->html($sending->content ?? '');
        $email->getHeaders()->addIdHeader('Message-ID', $id.'@homer.local');
        try {
            (new Mailer($transport))->send($email);
            $this->smtpLastUsed[$transportKey] = microtime(true);
        } catch (Throwable $error) {
            unset($this->smtpTransports[$transportKey], $this->smtpLastUsed[$transportKey]);
            try {
                $transport->stop();
            } catch (Throwable) {
                // The transport is already unusable; reconnect on the next send.
            }

            throw $error;
        }

        return $id;
    }

    public function close(): void
    {
        foreach ($this->smtpTransports as $transport) {
            try {
                $transport->stop();
            } catch (Throwable) {
                // A closed or broken SMTP stream has nothing left to release.
            }
        }
        $this->smtpTransports = [];
        $this->smtpLastUsed = [];
        $this->rabbit->disconnectOutgoing();
    }

    private function telegram(array $config, object $sending): mixed
    {
        $token = $this->required($config, 'token');
        if (! preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token)) {
            throw new DeliveryFailure('invalid_telegram_token');
        }
        $base = rtrim($config['apiBaseUrl'] ?? 'https://api.telegram.org', '/');
        $response = $this->http(['method' => 'post'], $base.'/bot'.$token.'/sendMessage', [
            'chat_id' => ProviderDestination::telegram((string) $sending->destination),
            'text' => $sending->content,
        ], 'post')->json();
        if (($response['ok'] ?? false) !== true) {
            throw new DeliveryFailure('telegram_result_unknown', uncertain: true);
        }

        return $response['result']['message_id'] ?? null;
    }

    private function sms(array $config, object $sending, string $fallback): mixed
    {
        $response = $this->http($config, $this->required($config, 'url'), [[
            'channelType' => 'SMS',
            'senderName' => $config['senderName'] ?? 'autorus.ru',
            'destination' => ProviderDestination::phone((string) $sending->destination),
            'content' => $sending->content,
        ]], 'post')->json();
        if (! is_array($response)) {
            throw new DeliveryFailure('sms_result_unknown', uncertain: true);
        }

        return $response['items'][0]['messageUuid'] ?? $fallback;
    }

    private function retailRocket(array $config, object $sending, ?object $message, string $fallback): string
    {
        $metadata = $message ? json_decode($message->metadata, flags: JSON_THROW_ON_ERROR) : (object) [];
        $urlString = $this->required($config, 'url');
        if (filter_var($urlString, FILTER_VALIDATE_URL) === false) {
            throw new DeliveryFailure('invalid_provider_configuration');
        }
        $url = new Uri($urlString);
        if (isset($metadata->campaignId) && (is_string($metadata->campaignId) || is_int($metadata->campaignId))) {
            $url = $url->withPath(rtrim($url->getPath(), '/').'/'.rawurlencode((string) $metadata->campaignId));
        }
        $apiKey = $config['apikey'] ?? $config['apiKeyValue'] ?? null;
        if (! is_string($apiKey) || $apiKey === '') {
            throw new DeliveryFailure('missing_provider_configuration');
        }
        $this->http($config, (string) $url, $metadata, 'get', [
            'apikey' => $apiKey,
            'email' => ProviderDestination::token((string) $sending->destination),
        ]);

        return $fallback;
    }

    private function firebase(array $config, object $sending, string $fallback): mixed
    {
        $score = $config['score'] ?? '3x1';
        $clickAction = $config['clickAction'] ?? 'arus_notification';
        if (! is_string($score) || ! is_string($clickAction)) {
            throw new DeliveryFailure('invalid_firebase_configuration');
        }
        if (isset($config['serviceAccount'])) {
            $account = $config['serviceAccount'];
            if (! is_array($account)) {
                throw new DeliveryFailure('invalid_firebase_credentials');
            }
            $project = rawurlencode($this->required($account, 'project_id'));
            $url = "https://fcm.googleapis.com/v1/projects/$project/messages:send";
            $payload = [
                'message' => [
                    'token' => ProviderDestination::token((string) $sending->destination),
                    'notification' => ['title' => $sending->subject, 'body' => $sending->content ?? ''],
                    'data' => ['score' => $score],
                    'android' => ['ttl' => '3600s', 'priority' => 'HIGH', 'notification' => ['click_action' => $clickAction]],
                ],
            ];
            $token = $this->firebaseToken($account);
            try {
                $response = $this->http(['headers' => ['Authorization' => 'Bearer '.$token]], $url, $payload, 'post')->json();
            } catch (DeliveryFailure $error) {
                if ($error->getMessage() !== 'provider_http_401') {
                    throw $error;
                }
                // A revoked/rotated key leaves a stale token in the cache; mint one fresh and retry once.
                Cache::forget($this->firebaseCacheKey($account));
                $token = $this->firebaseToken($account);
                $response = $this->http(['headers' => ['Authorization' => 'Bearer '.$token]], $url, $payload, 'post')->json();
            }

            return $response['name'] ?? null;
        }

        // Legacy-format payload is for an explicitly configured compatible gateway.
        $response = $this->http($config, $this->required($config, 'url'), [
            'to' => ProviderDestination::token((string) $sending->destination),
            'priority' => 10,
            'time_to_live' => 3600,
            'data' => ['score' => $score, 'title' => $sending->subject, 'body' => $sending->content],
            'notification' => ['title' => $sending->subject, 'body' => $sending->content, 'sound' => 'default', 'click_action' => $clickAction],
        ], 'post')->json();
        if (! is_array($response)) {
            throw new DeliveryFailure('firebase_result_unknown', uncertain: true);
        }
        if (($response['failure'] ?? 0) > 0 || isset($response['results'][0]['error'])) {
            throw new DeliveryFailure('firebase_rejected');
        }

        return $response['results'][0]['message_id'] ?? $fallback;
    }

    private function firebaseToken(array $account): string
    {
        $clientEmail = $this->required($account, 'client_email');

        // Reuse the OAuth access token for its lifetime instead of minting a fresh JWT
        // and exchanging it on every push notification.
        return Cache::remember($this->firebaseCacheKey($account), 3300, fn (): string => $this->requestFirebaseToken($account, $clientEmail));
    }

    private function firebaseCacheKey(array $account): string
    {
        return 'homer:firebase-token:'.hash('sha256', $this->required($account, 'client_email').'|'.($account['project_id'] ?? ''));
    }

    private function requestFirebaseToken(array $account, string $clientEmail): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $url = 'https://oauth2.googleapis.com/token';
        $jwt = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode([
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $url,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $key = openssl_pkey_get_private($this->required($account, 'private_key'));
        if ($key === false || ! openssl_sign($jwt, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new DeliveryFailure('invalid_firebase_credentials');
        }
        try {
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->withOptions($this->endpoint->options('oauth2.googleapis.com', 443))->post($url, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt.'.'.$encode($signature),
            ]);
        } catch (ConnectionException) {
            throw new DeliveryFailure('firebase_token_unavailable', retry: true);
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new DeliveryFailure('firebase_token_unavailable', retry: true);
        }
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new DeliveryFailure('firebase_token_rejected');
        }

        return $response->json('access_token');
    }

    private function http(array $config, string $url, array|object $data, string $default, array $query = []): Response
    {
        ProviderUrl::assertSecure($url);
        $uri = new Uri($url);
        $method = strtoupper($config['method'] ?? $default);
        $host = rtrim($uri->getHost(), '.');
        $headers = $config['headers'] ?? [];
        if (strtolower($uri->getScheme()) !== 'https' || $host === ''
            || ! is_array($headers) || array_key_exists('host', array_change_key_case($headers))
            || ! in_array($method, ['GET', 'POST', 'PATCH', 'PUT'], true)) {
            throw new DeliveryFailure('invalid_http_configuration');
        }
        $idempotencyKey = $config['idempotencyKey'] ?? null;
        if (is_string($idempotencyKey) && $idempotencyKey !== ''
            && ! array_key_exists('idempotency-key', array_change_key_case($headers))) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $uri = $uri->withHost($host);
        $request = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->withHeaders($headers);
        if ($uri->getUserInfo() !== '') {
            [$user, $password] = array_pad(explode(':', $uri->getUserInfo(), 2), 2, '');
            $request = $request->withBasicAuth(rawurldecode($user), rawurldecode($password));
            $uri = $uri->withUserInfo('');
        }
        $options = $this->endpoint->options($host, $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80));
        $options['json'] = $data;
        if ($query !== []) {
            parse_str($uri->getQuery(), $configuredQuery);
            $options['query'] = [...$configuredQuery, ...$query];
        }

        try {
            $response = $request->send($method, (string) $uri, $options);
        } catch (ConnectionException) {
            throw new DeliveryFailure('provider_outcome_unknown', uncertain: true, providerFailure: true);
        }

        if ($response->status() === 429) {
            throw new DeliveryFailure(
                'provider_rate_limited',
                retry: true,
                retryAfter: ProviderRetryAfter::seconds($response->header('Retry-After')),
            );
        }
        if (! $response->successful()) {
            throw new DeliveryFailure(
                'provider_http_'.$response->status(),
                uncertain: $response->serverError(),
                providerFailure: $response->serverError(),
            );
        }

        return $response;
    }

    private function required(array $config, string $field): string
    {
        if (! is_string($config[$field] ?? null) || $config[$field] === '') {
            throw new DeliveryFailure('missing_provider_configuration');
        }

        return $config[$field];
    }
}
