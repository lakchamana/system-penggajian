<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

final class PayrollBackupWorker
{
    private readonly PayrollBackupMysql $mysql;
    private readonly PayrollBackupStore $store;

    public function __construct(private readonly PayrollBackups $backups)
    {
        $this->store = $backups->store;
        $this->mysql = new PayrollBackupMysql($this->store);
    }

    public function run(bool $scheduled): void
    {
        $lock = $this->store->lock('worker.lock', $scheduled ? LOCK_EX | LOCK_NB : LOCK_EX);
        if (!$lock) return;
        try {
            if ($scheduled) $this->store->run('UPDATE settings SET heartbeat=? WHERE id=1', [time()]);
            $this->store->transaction(fn () => $this->backups->expireRestores());
            $maintenance = $this->store->settings()['maintenance'];
            if ($maintenance) {
                $job = $this->store->row('restores', $maintenance);
                if (!$job) throw new RuntimeException('Jurnal pemulihan tidak ditemukan.');
                if ($job['state'] === 'recovery_required') return;
                if ($job['safety_id'] !== null && in_array($job['state'], ['restoring','auditing','rolling_back'], true)) {
                    $this->recover($job);
                } else {
                    $this->finishRestore($job['id'], 'failed', 'Pemulihan terputus sebelum penggantian data.', false);
                }
                return;
            }
            $this->store->run("UPDATE backups SET state='failed',message=?,updated=? WHERE state IN ('dumping','verifying')",
                ['Proses sebelumnya terputus.', time()]);
            $this->backups->prune(true);
            if ($scheduled) $this->backups->queueAutomatic(PayrollBackupStore::now());
            while (true) {
                $restore = $this->store->db->query("SELECT * FROM restores WHERE state IN ('validating','queued') ORDER BY created LIMIT 1")->fetch();
                if ($restore) {
                    if ($restore['state'] === 'validating') $this->validateRestore($restore);
                    else $this->applyRestore($restore);
                    if ($this->store->settings()['maintenance']) return;
                    continue;
                }
                $backup = $this->store->db->query("SELECT * FROM backups WHERE state='queued' ORDER BY created,id LIMIT 1")->fetch();
                if (!$backup) return;
                $access = $this->store->lock('requests.lock', LOCK_SH, true);
                try {
                    $verified = $this->makeBackup($backup['id']);
                    if ($verified && $backup['slot'] !== null) $this->backups->prune();
                } finally {
                    fclose($access);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    public function recoverRequested(string $id): void
    {
        $lock = $this->store->lock('worker.lock', LOCK_EX | LOCK_NB);
        if (!$lock) throw new RuntimeException('Worker pemulihan sedang berjalan.');
        try {
            $job = $this->store->row('restores', $id);
            if (!$job || !$job['safety_id'] || !in_array($job['state'], ['recovery_required','restoring','auditing','rolling_back'], true)
                || $this->store->settings()['maintenance'] !== $id) {
                throw new RuntimeException('Pekerjaan pengembalian cadangan pengaman tidak ditemukan.');
            }
            $this->recover($job);
        } finally {
            fclose($lock);
        }
    }

    public function makeBackup(string $id): bool
    {
        $this->store->jobDirectory($id, true);
        try {
            $this->backups->updateBackup($id, 'dumping');
            $payload = $this->mysql->dump($id);
            $this->backups->updateBackup($id, 'verifying');
            $this->mysql->verify($id, $this->store->path("$id/backup.sql"), $payload);
            $this->store->writeJson("$id/manifest.json", [
                ...$payload, 'id' => $id, 'installation' => $this->store->config['installation'],
                'source' => $this->store->config['uuid'], 'database' => $this->store->config['database'],
                'verified_at' => time(),
            ]);
            $this->store->run("UPDATE backups SET state='verified',sha256=?,bytes=?,updated=? WHERE id=?",
                [$payload['sha256'], $payload['bytes'], time(), $id]);
            return true;
        } catch (Throwable $error) {
            $this->failure($id, $error);
            $this->backups->updateBackup($id, 'failed', 'Backup gagal. Periksa MySQL, ruang penyimpanan, atau log di server.');
            return false;
        }
    }

    private function validateRestore(array $job): void
    {
        $id = $job['id'];
        try {
            $db = $this->mysql->source();
            PayrollBackupMysql::assertActor($db, (int)$job['actor']);
            $expected = $this->store->readJson("$id/expected.json");
            if (PayrollBackupMysql::schema($db) !== $expected['schema']) {
                $this->backups->updateRestore($id, 'failed', 'Skema cadangan berbeda. Pilih cadangan dari versi Penggajian ini.');
                $this->backups->deleteUpload($id);
                return;
            }
            $this->mysql->verify($id, $this->store->path("$id/restore.sql"), $expected, true);
            $this->store->run("UPDATE restores SET state='ready',updated=?,expires=?,message=NULL WHERE id=?", [time(), time()+3600, $id]);
        } catch (Throwable $error) {
            $this->failure($id, $error);
            $this->backups->updateRestore($id, 'failed', 'File tidak lolos pemeriksaan pemulihan. Periksa cadangan, akun, dan log di server.');
            $this->backups->deleteUpload($id);
        }
    }

    private function applyRestore(array $job): void
    {
        $id = $job['id'];
        $access = null;
        $importStarted = false;
        try {
            if ((int)$job['expires'] <= time()) throw new RuntimeException('Konfirmasi sudah kedaluwarsa.');
            $this->store->transaction(function () use ($id): void {
                $statement = $this->store->run('UPDATE settings SET maintenance=? WHERE id=1 AND maintenance IS NULL', [$id]);
                if ($statement->rowCount() !== 1) throw new RuntimeException('Pemeliharaan lain sudah aktif.');
                $this->backups->updateRestore($id, 'safety');
            });
            $access = $this->drainRequests();
            $db = $this->mysql->source();
            PayrollBackupMysql::assertActor($db, (int)$job['actor']);
            PayrollBackupMysql::assertRecoverableAccounts($db);
            $expected = $this->store->readJson("$id/expected.json");
            $sql = $this->store->path("$id/restore.sql");
            PayrollBackupMysql::assertChecksum($sql, $expected['sha256']);
            if (PayrollBackupMysql::schema($db) !== $expected['schema']) throw new RuntimeException('Skema telah berubah setelah pemeriksaan.');
            $this->mysql->assertRestoreRights($db);
            $safety = $this->backups->insertBackup('safety', time());
            $this->store->run('UPDATE restores SET safety_id=? WHERE id=?', [$safety, $id]);
            $this->makeBackup($safety);
            $this->backups->assertArtifact($this->store->row('backups', $safety));
            $this->backups->updateRestore($id, 'restoring');
            $importStarted = true;
            $this->mysql->replace($id, $sql, $expected, fn () => $this->backups->updateRestore($id, 'auditing'));
            $this->finishRestore($id, 'completed', 'Data sudah dipulihkan. Silakan masuk kembali.', true);
        } catch (Throwable $error) {
            $this->failure($id, $error);
            if ($importStarted) {
                if ($access) { fclose($access); $access = null; }
                $this->recover($this->store->row('restores', $id));
            } else {
                $this->finishRestore($id, 'failed', 'Pemulihan dihentikan sebelum penggantian data. Periksa status backup pengaman dan log di server.', false);
            }
        } finally {
            if ($access) fclose($access);
        }
    }

    private function recover(array $job): void
    {
        $id = $job['id'];
        $access = null;
        try {
            $access = $this->drainRequests();
            $this->backups->updateRestore($id, 'rolling_back');
            $backup = $this->store->row('backups', (string)$job['safety_id']);
            if (!$backup || $backup['kind'] !== 'safety') throw new RuntimeException('Cadangan pengaman tidak tersedia.');
            [$sql, $expected] = $this->backups->assertArtifact($backup);
            $this->mysql->replace($id, $sql, $expected);
            $this->finishRestore($id, 'rolled_back', 'Cadangan pengaman sudah dikembalikan dan diperiksa. Silakan masuk kembali.', true);
        } catch (Throwable $failure) {
            $this->failure($id, $failure, 'recovery-error.json');
            $this->backups->updateRestore($id, 'recovery_required', 'Pengembalian data tertunda. Setelah gangguan diperbaiki, pilih Lanjutkan Pemulihan Pengaman.');
        } finally {
            if ($access) fclose($access);
        }
    }

    private function finishRestore(string $id, string $state, string $message, bool $renewSessions): void
    {
        $this->store->transaction(function () use ($id, $state, $message, $renewSessions): void {
            $this->backups->updateRestore($id, $state, $message);
            if ($renewSessions) {
                $this->store->run('UPDATE settings SET maintenance=NULL,generation=? WHERE id=1 AND maintenance=?', [bin2hex(random_bytes(16)), $id]);
            } else {
                $this->store->run('UPDATE settings SET maintenance=NULL WHERE id=1 AND maintenance=?', [$id]);
            }
        });
        $this->backups->deleteUpload($id);
    }

    private function drainRequests(): mixed
    {
        $deadline = microtime(true) + 60;
        do {
            $lock = $this->store->lock('requests.lock', LOCK_EX | LOCK_NB);
            if ($lock) return $lock;
            usleep(200000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Permintaan aktif belum selesai.');
    }

    private function failure(string $id, Throwable $error, string $file = 'error.json'): void
    {
        try {
            $this->store->writeJson("$id/$file", ['time' => time(), 'error' => $error->getMessage()]);
        } catch (Throwable) {
            error_log('Log privat backup belum bisa ditulis untuk pekerjaan ' . $id);
        }
    }
}
