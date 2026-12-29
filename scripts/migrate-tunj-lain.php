<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/bootstrap.php';

use App\Core\Database;

try {
    $database = Database::connection();
    $database->exec(file_get_contents(BASE_PATH.'/database/migrations/20261229-tunj-lain.sql'));
    $columnSettings = $database->query("SELECT TABLE_NAME, CHARACTER_SET_NAME, COLLATION_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='nip' AND TABLE_NAME IN ('karyawan','tunj_lain')")
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    $employeeNip = $columnSettings['karyawan'] ?? [];
    $allowanceNip = $columnSettings['tunj_lain'] ?? [];
    if (!$employeeNip || !$allowanceNip) throw new RuntimeException('Kolom NIP untuk master tunjangan belum tersedia.');

    if ($employeeNip !== $allowanceNip) {
        $charset = (string)$employeeNip['CHARACTER_SET_NAME'];
        $collation = (string)$employeeNip['COLLATION_NAME'];
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $charset) || !preg_match('/^[a-zA-Z0-9_]+$/D', $collation)) {
            throw new RuntimeException('Karakter dan aturan pencocokan NIP karyawan tidak valid.');
        }
        $database->exec("ALTER TABLE tunj_lain CONVERT TO CHARACTER SET $charset COLLATE $collation");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Master Tunjangan Lain-lain belum siap. '.$error->getMessage().PHP_EOL);
    exit(1);
}
