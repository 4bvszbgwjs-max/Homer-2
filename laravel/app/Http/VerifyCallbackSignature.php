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
            return $next($request);
        }

        $timestamp = (string) $request->header('X-Callback-Timestamp', '');
        $signature = (string) $request->header('X-Callback-Signature', '');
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
