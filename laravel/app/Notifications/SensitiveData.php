<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Application-level encryption for notification content and recipient PII.
 *
 * Content, HTML and JSON payloads use randomized authenticated encryption.
 * Values used for exact lookup (phone, email, subject, destination) use
 * deterministic AES-256-GCM. Deterministic ciphertext leaks equality, but
 * keeps exact-match queries and unique indexes working while the database
 * and backups no longer contain plaintext.
 */
final class SensitiveData
{
    private const RANDOM_PREFIX = 'enc:v1:';
    private const DETERMINISTIC_PREFIX = 'encd:v1:';

    public static function encrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (self::isValidCiphertext($value)) {
            return $value;
        }

        return self::RANDOM_PREFIX.Crypt::encryptString($value);
    }

    public static function encryptDeterministic(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (str_starts_with($value, self::DETERMINISTIC_PREFIX) && self::isValidCiphertext($value)) {
            return $value;
        }

        $iv = substr(hash_hmac('sha256', 'iv|'.$value, self::key(), true), 0, 12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $value,
            'aes-256-gcm',
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16,
        );
        if ($ciphertext === false) {
            throw new RuntimeException('sensitive_data_encryption_failed');
        }

        return self::DETERMINISTIC_PREFIX.base64_encode($iv.$tag.$ciphertext);
    }

    public static function decrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (str_starts_with($value, self::RANDOM_PREFIX)) {
            try {
                return Crypt::decryptString(substr($value, strlen(self::RANDOM_PREFIX)));
            } catch (DecryptException $error) {
                throw new SensitiveDataException('sensitive_data_invalid_ciphertext', 0, $error);
            }
        }
        if (! str_starts_with($value, self::DETERMINISTIC_PREFIX)) {
            return $value;
        }

        $raw = base64_decode(substr($value, strlen(self::DETERMINISTIC_PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new SensitiveDataException('sensitive_data_invalid_ciphertext');
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            self::key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );
        if ($plaintext === false) {
            throw new SensitiveDataException('sensitive_data_decryption_failed');
        }

        return $plaintext;
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::RANDOM_PREFIX)
            || str_starts_with($value, self::DETERMINISTIC_PREFIX);
    }

    private static function isValidCiphertext(string $value): bool
    {
        if (! self::isEncrypted($value)) {
            return false;
        }

        try {
            self::decrypt($value);

            return true;
        } catch (DecryptException|SensitiveDataException) {
            return false;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function encryptMessageFields(array $data): array
    {
        foreach (['subject', 'recipientId'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::encryptDeterministic($data[$field]);
            }
        }
        foreach (['content', 'shortContent', 'htmlContent', 'metadata', 'tags'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::encrypt($data[$field]);
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function encryptSendingFields(array $data): array
    {
        foreach (['subject', 'destination'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::encryptDeterministic($data[$field]);
            }
        }
        if (array_key_exists('content', $data) && (is_string($data['content']) || $data['content'] === null)) {
            $data['content'] = self::encrypt($data['content']);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function encryptRecipientFields(array $data): array
    {
        foreach (['phone', 'name', 'email'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::encryptDeterministic($data[$field]);
            }
        }
        foreach (['applicationFirebaseToken', 'telegramChatId'] as $field) {
            if (array_key_exists($field, $data) && (is_string($data[$field]) || $data[$field] === null)) {
                $data[$field] = self::encrypt($data[$field]);
            }
        }

        return $data;
    }

    public static function decryptMessage(object $row): object
    {
        return self::decryptObject($row, [
            'subject', 'recipientId', 'content', 'shortContent', 'htmlContent', 'metadata', 'tags',
        ]);
    }

    public static function decryptSending(object $row): object
    {
        return self::decryptObject($row, ['subject', 'content', 'destination']);
    }

    public static function decryptRecipient(object $row): object
    {
        return self::decryptObject($row, [
            'phone', 'name', 'email', 'applicationFirebaseToken', 'telegramChatId',
        ]);
    }

    /** @param list<string> $fields */
    private static function decryptObject(object $row, array $fields): object
    {
        foreach ($fields as $field) {
            if (! property_exists($row, $field)) {
                continue;
            }
            $value = $row->{$field};
            if (is_string($value)) {
                $row->{$field} = self::decrypt($value);
            }
        }

        return $row;
    }

    private static function key(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            $key = $decoded === false ? '' : $decoded;
        }
        if (strlen($key) !== 32) {
            throw new RuntimeException('app_key_must_be_32_bytes');
        }

        return hash_hmac('sha256', 'homer:sensitive-data:v1', $key, true);
    }
}
