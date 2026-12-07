<?php

declare(strict_types=1);

namespace App\Http;

use App\Api\ApiClients;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('sending.status')) {
            if (! self::isAuthorized($request)) {
                return $this->unauthorized();
            }
        } else {
            $client = app(ApiClients::class)->authenticate($request);
            if ($client === null) {
                return $this->unauthorized();
            }
            $scope = $this->scopeFor($request);
            if (! $client->allows($scope)) {
                return response()->json(['errors' => [[
                    'code' => 'forbidden',
                    'source' => 'detail',
                    'message' => 'This API client does not have the '.$scope.' scope.',
                ]]], 403, [
                    'Cache-Control' => 'no-store, private',
                    'Pragma' => 'no-cache',
                ]);
            }
            $request->attributes->set('api_client', $client);
        }

        if ($request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH')) {
            abort_if(strlen($request->getContent()) > JsonPayload::MAX_BYTES, 413);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function scopeFor(Request $request): string
    {
        $resource = $request->route('resource') ?? $request->route('record');
        if (! is_string($resource) || $resource === '') {
            $segments = explode('/', trim($request->path(), '/'));
            $resource = $segments[2] ?? '';
        }
        $write = ! in_array($request->method(), ['GET', 'HEAD'], true);

        return match ($resource) {
            'recipient' => $write ? 'recipients:write' : 'recipients:read',
            'channel' => $write ? 'channels:admin' : 'directory:read',
            'scenario' => $write ? 'directory:write' : 'directory:read',
            default => $write ? 'messages:write' : 'messages:read',
        };
    }

    private function unauthorized(): Response
    {
        return response()->json(['errors' => [[
            'code' => 'not_authenticated',
            'source' => 'detail',
            'message' => 'Authentication credentials were not provided or are invalid.',
        ]]], 401, [
            'WWW-Authenticate' => 'Bearer',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }

    public static function isAuthorized(Request $request): bool
    {
        if (! $request->routeIs('sending.status')) {
            return app(ApiClients::class)->authenticate($request) !== null;
        }

        $apiToken = config('homer.api_token');
        $expected = config('homer.callback_api_token');

        return is_string($expected) && $expected !== '' && $expected !== $apiToken
            && hash_equals($expected, (string) $request->bearerToken());
    }
}
