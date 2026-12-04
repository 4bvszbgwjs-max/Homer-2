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
            $scope = in_array($request->method(), ['GET', 'HEAD'], true) ? 'read' : 'write';
            if (! $client->allows($scope)) {
                return response()->json(['errors' => [[
                    'code' => 'forbidden',
                    'source' => 'detail',
                    'message' => 'This API client does not have the '.$scope.' scope.',
                ]]], 403);
            }
            $request->attributes->set('api_client', $client);
        }

        if ($request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH')) {
            abort_if(strlen($request->getContent()) > JsonPayload::MAX_BYTES, 413);
        }

        return $next($request);
    }

    private function unauthorized(): Response
    {
        return response()->json(['errors' => [[
            'code' => 'not_authenticated',
            'source' => 'detail',
            'message' => 'Authentication credentials were not provided or are invalid.',
        ]]], 401, ['WWW-Authenticate' => 'Bearer']);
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
