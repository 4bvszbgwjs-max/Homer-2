<?php

declare(strict_types=1);

namespace App\Admin;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminAccounts
{
    public const ROLES = ['viewer' => 'Наблюдатель', 'operator' => 'Оператор', 'admin' => 'Администратор'];

    private const DUMMY_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    public function query(): Builder
    {
        return DB::table('admin_accounts');
    }

    public function requiresLogin(): bool
    {
        return $this->query()->exists();
    }

    public function identity(Request $request): ?AdminIdentity
    {
        $session = $request->session()->get('signal_admin');
        if (is_array($session) && isset($session['id'], $session['signature'])) {
            if (AdminSessionPolicy::expired(
                $session,
                time(),
                (int) config('homer.admin_session_idle', 1800),
                (int) config('homer.admin_session_absolute', 43200),
            )) {
                $request->session()->forget('signal_admin');

                return null;
            }
            /** @var object{id: int, login: string, role: string, session_version: string, password_hash?: string}|null $account */
            $account = $this->query()->where('id', $session['id'])->where('active', true)->first();
            if ($account !== null && hash_equals($this->signature($account), $session['signature'])) {
                $request->session()->put('signal_admin', [...$session, 'lastActivity' => time()]);

                return new AdminIdentity((string) $account->login, (string) $account->role, (int) $account->id);
            }

            return null;
        }

        $hash = config('homer.admin_password_hash');
        $signature = $request->session()->get('homer_admin');
        if (is_string($hash) && $hash !== '' && is_string($signature)
            && hash_equals(hash('sha256', $hash), $signature) && ! $this->requiresLogin()
            && $this->legacyLoginAllowed()) {
            $createdAt = (int) $request->session()->get('homer_admin_at', 0);
            if (AdminSessionPolicy::expired(
                ['createdAt' => $createdAt, 'lastActivity' => $createdAt],
                time(),
                (int) config('homer.admin_session_idle', 1800),
                (int) config('homer.admin_session_absolute', 43200),
            )) {
                $request->session()->forget(['homer_admin', 'homer_admin_at']);

                return null;
            }

            return new AdminIdentity('legacy', 'admin');
        }

        return null;
    }

    public function authenticate(Request $request, ?string $login, string $password): bool
    {
        if ($this->loginIsLocked($request, $login)) {
            $this->auditLogin($login, 'login_locked');

            return false;
        }

        if (! $this->requiresLogin()) {
            if (! $this->legacyLoginAllowed()) {
                $this->recordLoginFailure($request, $login);

                return false;
            }
            $hash = config('homer.admin_password_hash');
            if (! is_string($hash) || $hash === '' || ! password_verify($password, $hash)) {
                $this->recordLoginFailure($request, $login);

                return false;
            }
            $request->session()->regenerate(true);
            $request->session()->forget('signal_admin');
            $request->session()->put('homer_admin', hash('sha256', $hash));
            $request->session()->put('homer_admin_at', time());
            $this->clearLoginFailures($request, $login);

            return true;
        }

        if (strlen($password) > 72 || str_contains($password, "\0")) {
            $this->recordLoginFailure($request, $login);

            return false;
        }
        $account = $this->query()->where('login', strtolower($login ?? ''))->first();
        $matches = password_verify($password, $account->password_hash ?? self::DUMMY_HASH);
        if (! $matches || ! $account?->active) {
            $this->recordLoginFailure($request, $login);

            return false;
        }

        $request->session()->regenerate(true);
        $request->session()->forget(['homer_admin', 'homer_admin_at']);
        $request->session()->put('signal_admin', [
            'id' => $account->id,
            'signature' => $this->signature($account),
            'createdAt' => time(),
            'lastActivity' => time(),
        ]);
        $this->clearLoginFailures($request, $login);

        return true;
    }

    private function loginKey(Request $request, ?string $login): string
    {
        return 'homer:login-fail:'.hash('sha256', strtolower($login ?? '').'|'.$request->ip());
    }

    private function loginIsLocked(Request $request, ?string $login): bool
    {
        return (int) Cache::get($this->loginKey($request, $login), 0)
            >= (int) config('homer.admin_login_max_attempts', 5);
    }

    private function recordLoginFailure(Request $request, ?string $login): void
    {
        $key = $this->loginKey($request, $login);
        $ttl = (int) config('homer.admin_login_lockout', 900);
        Cache::add($key, 0, $ttl);
        Cache::increment($key);
        $this->auditLogin($login, 'login_failed');
    }

    private function clearLoginFailures(Request $request, ?string $login): void
    {
        Cache::forget($this->loginKey($request, $login));
    }

    private function auditLogin(?string $login, string $action): void
    {
        try {
            self::audit(
                mb_substr($login ?: 'unknown', 0, 64),
                $action,
                'account',
                $login === null ? null : mb_substr($login, 0, 64),
            );
        } catch (\Throwable $error) {
            // Authentication must not fail because audit storage is temporarily unavailable.
            logger()->warning('Admin login audit failed.', ['error_class' => $error::class]);
        }
    }

    public function save(array $input, string $actor, ?int $id = null, ?int $actorId = null): void
    {
        $input['login'] = is_string($input['login'] ?? null) ? strtolower($input['login']) : null;
        $data = Validator::make($input, [
            'login' => ['required', 'alpha_dash:ascii', 'max:64', Rule::notIn(['legacy', 'console'])],
            'role' => ['required', Rule::in(array_keys(self::ROLES))],
            'active' => 'required|boolean',
            'password' => ($id === null ? 'required' : 'nullable').'|string|min:12|confirmed',
        ])->validate();
        $data['active'] = (bool) $data['active'];

        $password = $data['password'] ?? null;
        if ($password !== null && (strlen($password) > 72 || str_contains($password, "\0"))) {
            throw ValidationException::withMessages(['password' => 'Пароль должен занимать не более 72 байт и не содержать нулевых символов.']);
        }
        unset($data['password']);
        if ($password !== null) {
            $hash = defined('PASSWORD_ARGON2ID')
                ? password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 2])
                : password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $data['password_hash'] = $hash;
        }

        DB::transaction(function () use ($data, $actor, $id, $actorId): void {
            // Account edits are rare. Serialize the check that keeps one active administrator.
            DB::statement('lock table admin_accounts in share row exclusive mode');
            $others = $this->query()->when($id !== null, fn (Builder $query) => $query->where('id', '!=', $id));
            if ((clone $others)->where('login', $data['login'])->exists()) {
                throw ValidationException::withMessages(['login' => 'Этот логин уже используется.']);
            }
            if (($data['role'] !== 'admin' || ! $data['active'])
                && ! $others->where('role', 'admin')->where('active', true)->exists()) {
                throw ValidationException::withMessages(['role' => 'В системе должен остаться один активный администратор или больше.']);
            }
            if ($id === null) {
                $data['session_version'] = (string) Str::uuid();
                $key = $this->query()->insertGetId($data);
            } else {
                $account = $this->query()->where('id', $id);
                $previous = (clone $account)->first() ?? abort(404);
                if ($data['login'] !== $previous->login || $data['role'] !== $previous->role
                    || $data['active'] !== $previous->active || isset($data['password_hash'])) {
                    $data['session_version'] = (string) Str::uuid();
                }
                $account->update($data);
                $key = $id;
            }
            self::audit($actor, $id === null ? 'create' : 'update', 'account', (string) $key, actorId: $actorId);
        }, 3);
    }

    public static function audit(string $actor, string $action, string $resource, ?string $reference = null, ?int $count = null, ?int $actorId = null): void
    {
        DB::table('admin_audit')->insert([
            'occurred_at' => now(), 'actor' => $actor, 'actor_id' => $actorId, 'action' => $action,
            'resource' => $resource, 'reference' => $reference, 'record_count' => $count,
        ]);
    }

    private function signature(object $account): string
    {
        return hash('sha256', $account->session_version);
    }

    private function legacyLoginAllowed(): bool
    {
        return SecurityPolicy::legacyAdminAllowed(
            (string) app()->environment(),
            (bool) config('homer.allow_legacy_admin'),
        );
    }
}
