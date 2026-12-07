<?php

use App\Api\ApiClientIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $map = [
            'read' => ['messages:read', 'recipients:read', 'directory:read'],
            'write' => ['messages:write', 'recipients:write', 'directory:write'],
            '*' => [
                'messages:read', 'messages:write',
                'recipients:read', 'recipients:write',
                'directory:read', 'directory:write',
            ],
        ];

        DB::table('api_clients')->orderBy('id')->chunkById(500, function ($rows) use ($map): void {
            foreach ($rows as $row) {
            $scopes = json_decode((string) $row->scopes, true);
            if (! is_array($scopes)) {
                continue;
            }
            $expanded = [];
            foreach ($scopes as $scope) {
                if (! is_string($scope)) {
                    continue;
                }
                foreach ($map[$scope] ?? [$scope] as $replacement) {
                    $expanded[] = $replacement;
                }
            }
            $expanded = array_values(array_unique(array_intersect($expanded, ApiClientIdentity::SCOPES)));
            if ($expanded === []) {
                $expanded = ['messages:read'];
            }
            DB::table('api_clients')->where('id', $row->id)->update([
                'scopes' => json_encode($expanded, JSON_THROW_ON_ERROR),
                'updatedAt' => now(),
            ]);
            }
        });
    }

    public function down(): void
    {
        DB::table('api_clients')->orderBy('id')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
            $scopes = json_decode((string) $row->scopes, true);
            if (! is_array($scopes)) {
                continue;
            }
            $legacy = [];
            foreach ($scopes as $scope) {
                if (str_ends_with((string) $scope, ':write') || str_starts_with((string) $scope, 'channels:')) {
                    $legacy[] = 'write';
                } elseif (str_ends_with((string) $scope, ':read')) {
                    $legacy[] = 'read';
                }
            }
            DB::table('api_clients')->where('id', $row->id)->update([
                'scopes' => json_encode(array_values(array_unique($legacy ?: ['read'])), JSON_THROW_ON_ERROR),
                'updatedAt' => now(),
            ]);
            }
        });
    }
};
