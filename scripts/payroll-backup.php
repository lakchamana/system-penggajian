<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\{PayrollBackups, PayrollBackupStore, PayrollBackupWorker};

try {
    if (count($argv) !== 2) throw new RuntimeException('Gunakan --root, --setup, --tick, --work, --status, atau --recover=<id>.');
    $mode = $argv[1];
    if ($mode === '--root') {
        echo PayrollBackupStore::directory() . PHP_EOL;
        exit;
    }
    $store = PayrollBackupStore::open($mode === '--setup');
    if (!$store) throw new RuntimeException('Layanan backup belum dipasang.');
    if ($mode === '--setup') {
        echo 'Penyimpanan privat siap.' . PHP_EOL;
        exit;
    }
    if ($mode === '--status') {
        $settings = $store->settings();
        $last = $store->db->query("SELECT id,kind,state,bytes,updated FROM backups ORDER BY created DESC,id DESC LIMIT 1")->fetch();
        echo json_encode(['heartbeat'=>$settings['heartbeat'], 'maintenance'=>$settings['maintenance'], 'last_backup'=>$last ?: null], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit;
    }
    $worker = new PayrollBackupWorker(new PayrollBackups($store));
    if ($mode === '--tick' || $mode === '--work') $worker->run($mode === '--tick');
    elseif (str_starts_with($mode, '--recover=')) $worker->recoverRequested(substr($mode, 10));
    else throw new RuntimeException('Perintah backup tidak dikenal.');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
