<?php
declare(strict_types=1);
namespace App\Services;

use PDO;

final class PayslipOfficers
{
    public const UNAVAILABLE = 'Nama petugas slip belum tersedia. Hubungi pengelola.';

    public function __construct(private PDO $db) {}

    /** @return array<int, string>|null */
    public function forRows(array $rows): ?array
    {
        $ids = array_values(array_unique(array_column($rows, 'id')));
        $names = [];

        foreach (array_chunk($ids, 250) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $query = $this->db->prepare("
                SELECT a.record_key, JSON_EXTRACT(a.after_data, '$._officer_name') AS saved_name, u.name AS account_name
                FROM audit_log a
                LEFT JOIN app_users u ON u.id = a.user_id AND u.role = 'superadmin'
                WHERE a.entity = 'penghasilan' AND a.action IN ('create', 'update') AND a.record_key IN ($marks)
                ORDER BY a.id DESC
            ");
            $query->execute(array_map('strval', $chunk));
            while ($entry = $query->fetch()) {
                $id = (int)$entry['record_key'];
                if (isset($names[$id])) continue;
                $savedName = json_decode($entry['saved_name'] ?? 'null');
                $name = is_string($savedName) ? trim($savedName) : '';
                if ($name === '') $name = trim((string)$entry['account_name']);
                if ($name !== '') $names[$id] = $name;
            }
        }

        if (count($names) === count($ids)) return $names;
        $fallback = $this->fallback();
        return $fallback === '' ? null : $names + array_fill_keys($ids, $fallback);
    }

    private function fallback(): string
    {
        $username = trim((string)($_ENV['PAYSLIP_ADMIN_USERNAME'] ?? ''));
        $query = $this->db->prepare("
            SELECT name FROM app_users
            WHERE role = 'superadmin' AND is_active = 1 AND TRIM(name) <> ''
            ORDER BY (username = ?) DESC, id
            LIMIT 1
        ");
        $query->execute([$username]);
        return trim((string)$query->fetchColumn());
    }
}
