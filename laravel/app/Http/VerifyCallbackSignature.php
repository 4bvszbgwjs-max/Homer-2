<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class VerifyCallbackSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $keyIdHeader = $request->header('X-Callback-Key-Id', 'legacy');
        $keyId = is_string($keyIdHeader) ? trim($keyIdHeader) : 'legacy';
        if (preg_match('/\A[A-Za-z0-9_.-]{1,32}\z/D', $keyId) !== 1) {
            return $this->reject();
        }
        $secrets = config('homer.callback_secrets', []);
        $secret = is_array($secrets) && is_string($secrets[$keyId] ?? null) ? $secrets[$keyId] : null;
        if ($secret === null && $keyId === 'legacy') {
            $legacy = config('homer.callback_secret');
            $secret = is_string($legacy) && $legacy !== '' ? $legacy : null;
        }
        if ($secret === null) {
            if (app()->environment() === 'production') {
                return $this->reject();
            }
            logger()->warning('Callback HMAC is disabled because no callback secret is configured.');

            return $next($request);
        }

        $timestampHeader = $request->header('X-Callback-Timestamp', '');
        $signatureHeader = $request->header('X-Callback-Signature', '');
        $timestamp = is_string($timestampHeader) ? $timestampHeader : '';
        $signature = is_string($signatureHeader) ? $signatureHeader : '';
        $body = $request->getContent();
        if (! CallbackSignature::verify($secret, $timestamp, $body, $signature)) {
            return $this->reject();
        }

        $replayKey = 'homer:callback:replay:'.hash('sha256', $keyId.':'.$signature.':'.$body);
        if (! Cache::add($replayKey, true, 600)) {
            return $this->reject();
        }
        $channels = config('homer.callback_key_channels', []);
        $request->attributes->set('callback_key_id', $keyId);
        $request->attributes->set(
            'callback_channels',
            is_array($channels) && is_array($channels[$keyId] ?? null) ? $channels[$keyId] : null,
        );

        return $next($request);
    }

    private function reject(): JsonResponse
    {
        return response()->json(['errors' => [[
            'code' => 'not_authenticated',
            'source' => 'detail',
            'message' => 'Callback signature is invalid or already used.',
        ]]], 401);
    }
}
