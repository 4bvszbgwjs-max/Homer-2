<?php

declare(strict_types=1);

namespace App\Http;

use App\Api\ApiClientIdentity;
use App\Admin\AdminAccounts;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class AuditApiMutation
{
    private const MUTATIONS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! in_array($request->method(), self::MUTATIONS, true) || $response->getStatusCode() >= 400) {
            return $response;
        }

        try {
            $resource = $request->route('resource') ?? $request->route('record') ?? 'api';
            $resource = is_string($resource) ? $resource : 'api';
            $reference = $request->route('key');
            $reference = is_scalar($reference) ? (string) $reference : null;
            $client = $request->attributes->get('api_client');
            AdminAccounts::audit(
                $client instanceof ApiClientIdentity ? $client->actor() : 'api',
                strtolower($request->method()),
                mb_substr($resource, 0, 30),
                $reference === null ? null : mb_substr((string) $reference, 0, 64),
            );
        } catch (Throwable $error) {
            logger()->warning('API audit write failed.', ['error_class' => $error::class]);
        }

        return $response;
    }
}
