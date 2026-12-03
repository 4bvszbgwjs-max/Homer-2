<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Support\Collection;

final class ScenarioRouting
{
    private const DESTINATION = [
        'notices' => 'phone',
        'builtinEmail' => 'email',
        'smsIdgtl' => 'phone',
        'emailRetailRocket' => 'email',
        'pushFirebase' => 'applicationFirebaseToken',
        'telegram' => 'telegramChatId',
    ];

    public function selectChannels(array $first, array $every, ?object $recipient, Collection $available, array $metadata): array
    {
        $chosen = [];
        foreach ($first as $rule) {
            if (! is_array($rule) || ! is_string($rule['channel'] ?? null)) {
                continue;
            }
            if (($rule['isActive'] ?? false) && $available->has($rule['channel']) && $this->matches($rule, $recipient)
                && $this->destination($metadata, $recipient, $rule, $available->get($rule['channel'])) !== null) {
                $chosen[$rule['channel']] = $rule;
                break;
            }
        }

        foreach ($every as $rule) {
            if (! is_array($rule) || ! is_string($rule['channel'] ?? null)) {
                continue;
            }
            if (($rule['isActive'] ?? false) && $available->has($rule['channel']) && $this->matches($rule, $recipient)) {
                $code = $rule['channel'];
                if (isset($chosen[$code]) && $this->destination($metadata, $recipient, $rule, $available->get($code)) === null) {
                    continue;
                }
                $chosen[$code] = $rule;
            }
        }

        return $chosen;
    }

    private function matches(array $rule, ?object $recipient): bool
    {
        foreach ($rule['fieldsConditions'] ?? [] as $condition => $fields) {
            foreach ($fields as $field) {
                $value = $recipient?->{$field};
                $matches = match ($condition) {
                    'notNone' => (bool) $value,
                    'equalTrue' => $value === true,
                    'equalFalse' => $value === false,
                    default => false,
                };
                if (! $matches) {
                    return false;
                }
            }
        }

        return true;
    }

    public function destination(array $metadata, ?object $recipient, array $rule, string $sender): ?string
    {
        $path = $rule['destinationFieldPath'] ?? '';
        $field = $rule['destinationField'] ?? self::DESTINATION[$sender] ?? '';
        if ($path === '' && $field === '') {
            return null;
        }
        $value = $recipient?->{$field};
        if ($path !== '') {
            $value = $metadata;
            foreach (explode('.', $path) as $segment) {
                $value = is_array($value) ? ($value[$segment] ?? null) : null;
            }
        }

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' || mb_strlen($value) > 200 ? null : $value;
    }
}
