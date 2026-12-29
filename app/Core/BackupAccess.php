<?php
declare(strict_types=1);

namespace App\Core;

use App\Services\PayrollBackupStore;
use RuntimeException;

final class BackupAccess
{
    private static bool $entered = false;
    private static string $generation = '0';

    public static function enter(): string
    {
        if (self::$entered) return self::$generation;
        $store = PayrollBackupStore::open();
        if (!$store) {
            self::$entered = true;
            return self::$generation;
        }

        if ($store->settings()['maintenance']) throw new RuntimeException('Database sedang dipulihkan.');
        $lock = $store->lock('requests.lock', LOCK_SH | LOCK_NB, true);
        if (!$lock) throw new RuntimeException('Database sedang dipulihkan.');
        $settings = $store->settings();
        if ($settings['maintenance']) {
            fclose($lock);
            throw new RuntimeException('Database sedang dipulihkan.');
        }
        register_shutdown_function(static fn () => fclose($lock));
        self::$generation = (string)$settings['generation'];
        self::$entered = true;
        return self::$generation;
    }
}
