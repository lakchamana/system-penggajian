<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app/bootstrap.php';

use App\Core\Database;

try {
    $employeeDetailsDb = Database::connection();
    $employeeDetailsLock = 'payroll_employee_details:'.substr(hash('sha256', $employeeDetailsDb->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
    $employeeDetailsGuard = $employeeDetailsDb->prepare('SELECT GET_LOCK(?, 15)');
    $employeeDetailsGuard->execute([$employeeDetailsLock]);
    if ((int)$employeeDetailsGuard->fetchColumn() !== 1) {
        throw new RuntimeException('Pembaruan tabel karyawan sedang berjalan.');
    }
    try {
        $employeeDetailColumns = $employeeDetailsDb->query('SHOW COLUMNS FROM karyawan')->fetchAll(PDO::FETCH_COLUMN);
        $employeeDetailChanges = [];
        if (!in_array('no_rek', $employeeDetailColumns, true)) {
            $employeeDetailChanges[] = 'ADD COLUMN no_rek VARCHAR(32) NULL AFTER t_lembur';
        }
        if (!in_array('email', $employeeDetailColumns, true)) {
            $employeeDetailChanges[] = 'ADD COLUMN email VARCHAR(254) NULL AFTER no_rek';
        }
        if ($employeeDetailChanges) {
            $employeeDetailsDb->exec('ALTER TABLE karyawan '.implode(', ', $employeeDetailChanges));
        }
    } finally {
        $employeeDetailsRelease = $employeeDetailsDb->prepare('SELECT RELEASE_LOCK(?)');
        $employeeDetailsRelease->execute([$employeeDetailsLock]);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Kolom No. Rek dan Email belum siap. '.$error->getMessage().PHP_EOL);
    exit(1);
}
