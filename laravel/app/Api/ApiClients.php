<?php

declare(strict_types=1);

namespace App\Api;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ApiClients
{
    public function authenticate(Request $request): ?ApiClientIdentity
    {
        if ($request->routeIs('sending.status')) {
            return null;
        }

        $token = $request->bearerToken();
        if (! is_string($token) || $token === '') {
            return null;
        }

        $callbackToken = config('homer.callback_api_token');
        if (is_string($callbackToken) && $callbackToken !== '' && hash_equals($callbackToken, $token)) {
            return null;
        }

        $legacyToken = config('homer.api_token');
        if ((bool) config('homer.allow_legacy_api', false)
            && is_string($legacyToken) && $legacyToken !== ''
            && hash_equals($legacyToken, $token)) {
            return new ApiClientIdentity(0, 'legacy', ApiClientIdentity::SCOPES, true);
        }

        try {
            $row = DB::table('api_clients')
                ->where('token_hash', hash('sha256', $token))
                ->where('active', true)
                ->first();
        } catch (QueryException) {
            // The table may not exist during a fresh checkout before migrations.
            return null;
        }
        if ($row === null) {
            return null;
        }

        $scopes = json_decode((string) $row->scopes, true);
        if (! is_array($scopes)) {
            return null;
        }
        $scopes = array_values(array_filter($scopes, static fn ($scope): bool => is_string($scope)));
        try {
            if (Cache::add('homer:api-client-used:'.$row->id, true, 60)) {
                DB::table('api_clients')->where('id', $row->id)->update([
                    'lastUsedAt' => now(),
                    'lastUsedIp' => $request->ip(),
                    'updatedAt' => now(),
                ]);
            }
        } catch (Throwable) {
            // Usage telemetry must never reject an otherwise valid API request.
        }

        return new ApiClientIdentity((int) $row->id, (string) $row->name, $scopes);
    }

    /** @param array<int, mixed> $scopes */
    public function create(string $name, array $scopes): string
    {
        $name = trim($name);
        $scopes = array_values(array_unique(array_filter($scopes, static fn ($scope): bool => is_string($scope))));
        if ($name === '' || mb_strlen($name) > 64) {
            throw ValidationException::withMessages(['name' => 'Client name must be between 1 and 64 characters.']);
        }
        $allowed = ApiClientIdentity::SCOPES;
        if ($scopes === [] || array_diff($scopes, $allowed) !== []) {
            throw ValidationException::withMessages([
                'scopes' => 'Allowed scopes: '.implode(', ', $allowed).'.',
            ]);
        }

        $token = Str::random(64);
        DB::table('api_clients')->insert([
            'name' => $name,
            'token_hash' => hash('sha256', $token),
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            'active' => true,
            'createdAt' => now(),
            'updatedAt' => now(),
        ]);

        return $token;
    }
}
