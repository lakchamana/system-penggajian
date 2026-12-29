<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$name = 'payroll_backup_test_' . bin2hex(random_bytes(5));
$_ENV['DB_DATABASE'] = $name;
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Services\{PayrollBackups, PayrollBackupMysql, PayrollBackupStore, PayrollBackupWorker};
use App\Core\Database;

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
});

function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$root = PayrollBackupStore::directory();
$mysql = getenv('PAYROLL_BACKUP_MYSQL_BIN') ?: (glob(dirname(BASE_PATH, 2) . '/bin/mysql/*/bin/mysqld.exe')[0] ?? '');
$_ENV['PAYROLL_BACKUP_MYSQL_BIN'] = is_dir($mysql) ? $mysql : dirname($mysql);
$server = Database::connection(false);
$passed = false;
$store = null;
$backups = null;
$worker = null;

try {
    ob_start();
    require BASE_PATH . '/scripts/install.php';
    ob_end_clean();
    $db = Database::connection();
    ensure($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'Fixture target identity differs');
    $insert = $db->prepare("INSERT INTO app_users(username,password_hash,name,role) VALUES('qa_backup',?,'Sebelum revisi','superadmin')");
    $insert->execute([password_hash('FixtureBackup_137!', PASSWORD_DEFAULT)]);
    $actor = (int)$db->lastInsertId();

    ensure(mkdir($root, 0700, true), 'Cannot prepare isolated backup fixture');
    fwrite(STDOUT, "Fixture storage: $root" . PHP_EOL);
    $store = PayrollBackupStore::open(true);
    $backups = new PayrollBackups($store);
    $worker = new PayrollBackupWorker($backups);
    $request = bin2hex(random_bytes(16));
    $backupId = $backups->queueManual($request);
    ensure($backups->queueManual($request) === $backupId, 'Manual double-submit created a duplicate');
    $worker->run(false);
    $manual = $store->row('backups', $backupId);
    ensure($manual['state'] === 'verified', 'Manual backup did not verify');
    [$file, $manifest] = $backups->assertArtifact($manual);
    ensure($manifest['verified_at'] >= $manual['created'], 'Verification evidence is missing');
    ensure($store->settings()['heartbeat'] === null, 'Manual backup changed heartbeat');
    echo "PASS: consistent dump, isolated restore, matching fingerprints, manual request deduplication.\n";

    $upload = ['tmp_name'=>$file, 'name'=>'test.sql', 'error'=>UPLOAD_ERR_OK];
    $changed = $store->path('changed.sql');
    copy($file, $changed);
    file_put_contents($changed, "\n-- changed\n", FILE_APPEND);
    try {
        $backups->stageRestore([...$upload, 'tmp_name'=>$changed], $actor, false);
        throw new RuntimeException('Tampered SQL was accepted');
    } catch (InvalidArgumentException) {}
    unlink($changed);
    $db->exec('CREATE TABLE incompatible_fixture (id INT PRIMARY KEY) ENGINE=InnoDB');
    $incompatible = $backups->stageRestore($upload, $actor, false);
    $worker->run(false);
    ensure($store->row('restores', $incompatible['id'])['state'] === 'failed', 'Different schema was accepted');
    $db->exec('DROP TABLE incompatible_fixture');

    $db->exec("UPDATE app_users SET name='Sesudah revisi'");
    $access = $backups->stageRestore($upload, $actor, false);
    $worker->run(false);
    $id = $access['id'];
    ensure($backups->authorizeRestore($access, $actor + 1) === null, 'Wrong actor authorized');
    ensure($backups->authorizeRestore($access, $actor)['state'] === 'ready', 'Restore preview did not verify');
    ensure($db->query('SELECT name FROM app_users')->fetchColumn() === 'Sesudah revisi', 'Preview wrote to source database');
    try {
        $backups->confirmRestore($id, '1', 'SETUJU');
        throw new RuntimeException('Invalid confirmation was accepted');
    } catch (InvalidArgumentException) {}
    $backups->confirmRestore($id, '1', 'PULIHKAN DATABASE');
    $backups->confirmRestore($id, '1', 'PULIHKAN DATABASE');
    $worker->run(false);
    $job = $store->row('restores', $id);
    ensure($job['state'] === 'completed', 'Confirmed restore failed: ' . $job['state']);
    ensure($db->query('SELECT name FROM app_users')->fetchColumn() === 'Sebelum revisi', 'Restore did not apply selected data');
    ensure($store->settings()['maintenance'] === null && $store->settings()['generation'] !== '0', 'Restore did not close maintenance and invalidate sessions');
    $safety = $store->row('backups', $job['safety_id']);
    ensure($safety['state'] === 'verified' && $safety['kind'] === 'safety', 'Verified safety backup is missing');
    echo "PASS: altered SQL and incompatible schema rejected, review read-only, confirmation, safety backup, recovery and session generation.\n";

    $db->exec("UPDATE app_users SET name='Impor terputus'");
    $store->run("UPDATE restores SET state='restoring' WHERE id=?", [$id]);
    $store->run('UPDATE settings SET maintenance=? WHERE id=1', [$id]);
    $previousGeneration = $store->settings()['generation'];
    $worker->run(false);
    ensure($store->row('restores', $id)['state'] === 'rolled_back', 'Interrupted restore did not roll back');
    ensure($db->query('SELECT name FROM app_users')->fetchColumn() === 'Sesudah revisi', 'Recovery did not apply the safety backup');
    ensure($store->settings()['generation'] !== $previousGeneration, 'Recovery did not invalidate sessions');
    $worker->run(true);
    $auto = $store->db->query("SELECT * FROM backups WHERE kind='scheduled' AND state='verified'")->fetch();
    ensure(is_array($auto), 'Initial scheduled backup did not verify');
    $backups->queueAutomatic(PayrollBackupStore::now());
    ensure((int)$store->db->query("SELECT COUNT(*) FROM backups WHERE slot IS NOT NULL")->fetchColumn() === 1, 'Duplicate scheduled backup');
    $settings = $store->settings();
    $backups->saveSettings($settings['daily_time'], '1', (string)$settings['version']);
    $store->run('UPDATE backups SET created=? WHERE id IN (?,?,?)', [time()-172800, $auto['id'], $manual['id'], $safety['id']]);
    ensure(is_file($store->path($auto['id'] . '/backup.sql')), 'Policy saved and deleted a backup too early');
    $nextWeek = PayrollBackupStore::now()->modify('+7 days')->setTime(10, 0);
    $due = $nextWeek->modify('-1 day')->format('Y-m-d');
    $backups->queueAutomatic($nextWeek);
    $backups->queueAutomatic($nextWeek);
    $scheduled = $store->run('SELECT id,kind FROM backups WHERE slot=?', [$due])->fetchAll();
    ensure(count($scheduled) === 1 && $scheduled[0]['kind'] === 'catchup', 'A missed evening did not queue one catch-up job');
    $replacement = $scheduled[0]['id'];
    $worker->run(false);
    ensure($store->row('backups', $replacement)['state'] === 'verified', 'Replacement did not verify');
    ensure($store->row('backups', $auto['id'])['state'] === 'expired' && !is_file($store->path($auto['id'] . '/backup.sql')), 'Old automatic backup did not expire');
    ensure($store->row('backups', $manual['id'])['state'] === 'verified' && $store->row('backups', $safety['id'])['state'] === 'verified', 'Retention deleted manual or safety backup');
    echo "PASS: interrupted import recovery, Windows-ready schedule, single job, retention after verified replacement.\n";
    $passed = true;
} finally {
    if (preg_match('/^payroll_backup_test_[a-f0-9]{10}$/D', $name)) {
        $server->exec("DROP DATABASE IF EXISTS `$name`");
    }
    if ($passed && ($absolute = realpath($root)) && PayrollBackupStore::normalize($absolute) === PayrollBackupStore::normalize($root)) {
        unset($worker, $backups, $store);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            if ($item->isLink() || PayrollBackupStore::normalize($item->getPathname()) !== PayrollBackupStore::normalize((string)$item->getRealPath())) {
                throw new RuntimeException('Fixture storage contains a redirected path');
            }
            if ($item->isDir()) rmdir($item->getPathname()); else unlink($item->getPathname());
        }
        rmdir($absolute);
    }
}
