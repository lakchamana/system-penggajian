<?php
declare(strict_types=1);

namespace App\Core;

enum Portal: string
{
    case Admin = 'superadmin';
    case Employee = 'karyawan';

    public static function forPath(string $path): ?self
    {
        return match ($path) {
            '/', '/login', '/karyawan', '/karyawan/login', '/karyawan/logout',
            '/karyawan/slip', '/karyawan/slip/pdf', '/karyawan/slip/detail',
            '/karyawan/ubah-password' => self::Employee,
            '/admin', '/admin/login', '/admin/logout', '/admin/setup',
            '/admin/forgot-password', '/admin/reset-password',
            '/setup', '/forgot-password', '/reset-password',
            '/akun-karyawan', '/akun-karyawan/password', '/profil', '/migrasi',
            '/arsip', '/transaksi', '/transaksi/form', '/laporan', '/backup', '/backup/unduh',
            '/backup/progres', '/api/backup/progres',
            '/api/karyawan', '/api/bagian', '/api/hitung' => self::Admin,
            default => str_starts_with($path, '/master/') ? self::Admin : null,
        };
    }

    public function loginPath(): string
    {
        return $this === self::Admin ? '/admin/login' : '/karyawan/login';
    }

    public function homePath(): string
    {
        return $this === self::Admin ? '/admin' : '/karyawan/slip';
    }

    public function logoutPath(): string
    {
        return $this === self::Admin ? '/admin/logout' : '/karyawan/logout';
    }

    public function startSession(): void
    {
        session_name($this === self::Admin ? 'mh_payroll_admin' : 'mh_payroll_employee');
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'path' => app_base_path() . '/',
            'domain' => '',
        ]);
        session_start();
    }

    public function allowsAddress(string $configured, string $remote): bool
    {
        if ($this === self::Employee || trim($configured) === '') {
            return true;
        }

        $addresses = [];
        foreach (explode(',', $configured) as $value) {
            $address = self::packedIp(trim($value));
            if ($address === null) return false;
            $addresses[] = $address;
        }
        $client = self::packedIp($remote);
        return $client !== null && in_array($client, $addresses, true);
    }

    private static function packedIp(string $value): ?string
    {
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($value);
        if ($packed === false) return null;
        $mappedPrefix = str_repeat("\0", 10) . "\xff\xff";
        return strlen($packed) === 16 && str_starts_with($packed, $mappedPrefix)
            ? substr($packed, 12)
            : $packed;
    }
}
