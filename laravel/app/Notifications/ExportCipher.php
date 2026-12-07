<?php

declare(strict_types=1);

namespace App\Notifications;

use RuntimeException;

final class ExportCipher
{
    public static function seal(string $path): string
    {
        $size = filesize($path);
        if ($size === false || $size > (int) config('homer.export_max_bytes', 64 * 1024 * 1024)) {
            @unlink($path);
            throw new RuntimeException('export_file_too_large');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            @unlink($path);
            throw new RuntimeException('export_file_unreadable');
        }
        $encrypted = SensitiveData::encrypt($contents);
        if ($encrypted === null) {
            @unlink($path);
            throw new RuntimeException('export_file_encryption_failed');
        }

        $temporary = tempnam(dirname($path), 'export-');
        if ($temporary === false) {
            @unlink($path);
            throw new RuntimeException('export_file_encryption_failed');
        }
        try {
            if (file_put_contents($temporary, $encrypted, LOCK_EX) === false) {
                throw new RuntimeException('export_file_encryption_failed');
            }
            chmod($temporary, 0600);
            $sealed = $path.'.enc';
            if (! rename($temporary, $sealed)) {
                throw new RuntimeException('export_file_encryption_failed');
            }
            @unlink($path);

            return $sealed;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public static function open(string $path): string
    {
        if (! str_ends_with($path, '.enc')) {
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('export_file_unreadable');
            }

            return $contents;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('export_file_unreadable');
        }
        $plaintext = SensitiveData::decrypt($contents);
        if ($plaintext === null) {
            throw new RuntimeException('export_file_decryption_failed');
        }

        return $plaintext;
    }

    public static function isSealed(string $path): bool
    {
        return str_ends_with($path, '.enc');
    }
}
