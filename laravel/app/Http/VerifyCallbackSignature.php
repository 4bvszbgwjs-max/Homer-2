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
        $secret = config('homer.callback_secret');
        if (! is_string($secret) || $secret === '') {
            if (app()->environment() === 'production') {
                return $this->reject();
            }
            logger()->warning('Callback HMAC is disabled because HOMER_CALLBACK_SECRET is empty.');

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

        $replayKey = 'homer:callback:replay:'.hash('sha256', $signature.':'.$body);
        if (! Cache::add($replayKey, true, 600)) {
            return $this->reject();
        }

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
