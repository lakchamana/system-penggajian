<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class PayrollBackups
{
    public const ACTIVE_BACKUP = "'queued','dumping','verifying'";
    public const ACTIVE_RESTORE = "'validating','ready','queued','safety','restoring','auditing','rolling_back','recovery_required'";
    public const MAX_UPLOAD = 100 * 1024 * 1024;

    public function __construct(public readonly PayrollBackupStore $store) {}

    public function saveSettings(mixed $time, mixed $days, mixed $version): void
    {
        if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)
            || !is_string($days) || !preg_match('/^\d{1,3}$/D', $days) || (int)$days < 1 || (int)$days > 365
            || !is_string($version) || !ctype_digit($version)) {
            throw new InvalidArgumentException('Isi jam yang valid dan masa simpan 1–365 hari.');
        }
        $this->store->transaction(function () use ($time, $days, $version): void {
            $settings = $this->store->settings();
            if ((int)$settings['version'] !== (int)$version) throw new InvalidArgumentException('Pengaturan sudah berubah. Muat ulang halaman.');
            $start = $time === $settings['daily_time'] ? $settings['schedule_start'] : PayrollBackupStore::now()->getTimestamp();
            $this->store->run('UPDATE settings SET daily_time=?,retention_days=?,schedule_start=?,version=version+1 WHERE id=1',
                [$time, (int)$days, $start]);
        });
    }

    public function nextSchedule(DateTimeImmutable $now): DateTimeImmutable
    {
        $settings = $this->store->settings();
        $today = self::scheduledTime($now, $settings['daily_time']);
        $fulfilled = $this->store->run("SELECT 1 FROM backups WHERE slot=? AND state IN ('verified','expiring','expired')", [$now->format('Y-m-d')])->fetchColumn();
        if ($fulfilled || $today->getTimestamp() < (int)$settings['schedule_start']) return $today->modify('+1 day');
        return $today;
    }

    public function queueAutomatic(DateTimeImmutable $now): void
    {
        $this->store->transaction(function () use ($now): void {
            $settings = $this->store->settings();
            $lastDue = self::scheduledTime($now, $settings['daily_time']);
            if ($now < $lastDue) $lastDue = $lastDue->modify('-1 day');
            $any = $this->store->db->query('SELECT 1 FROM backups WHERE slot IS NOT NULL LIMIT 1')->fetchColumn();
            if (!$any && (int)$settings['version'] === 1) $lastDue = $now;
            if ($lastDue->getTimestamp() < (int)$settings['schedule_start']) return;
            $day = $lastDue->format('Y-m-d');
            if ($this->store->run("SELECT 1 FROM backups WHERE slot>=? AND state IN (" . self::ACTIVE_BACKUP . ",'verified','expired','expiring')", [$day])->fetchColumn()) return;
            if ($this->store->run("SELECT 1 FROM backups WHERE slot IS NOT NULL AND state='failed' AND updated>? LIMIT 1",
                [$now->getTimestamp() - 900])->fetchColumn()) return;
            $kind = $day === $now->format('Y-m-d') ? 'scheduled' : 'catchup';
            $this->insertBackup($kind, $now->getTimestamp(), $day);
        });
    }

    private static function scheduledTime(DateTimeImmutable $day, string $time): DateTimeImmutable
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));
        return $day->setTime($hour, $minute);
    }

    public function queueManual(mixed $key): string
    {
        if (!is_string($key) || !PayrollBackupStore::validId($key)) throw new InvalidArgumentException('Permintaan backup tidak valid. Muat ulang halaman.');
        return $this->store->transaction(function () use ($key): string {
            $existing = $this->store->run('SELECT id FROM backups WHERE request_key=?', [$key])->fetchColumn();
            if ($existing) return $existing;
            $waiting = $this->store->db->query("SELECT id FROM backups WHERE kind='manual' AND state IN (" . self::ACTIVE_BACKUP . ") LIMIT 1")->fetchColumn();
            return $waiting ?: $this->insertBackup('manual', time(), null, $key);
        });
    }

    public function insertBackup(string $kind, int $now, ?string $day = null, ?string $key = null): string
    {
        $id = bin2hex(random_bytes(16));
        $this->store->run("INSERT INTO backups(id,kind,state,slot,request_key,created,updated) VALUES(?,?,'queued',?,?,?,?)",
            [$id, $kind, $day, $key, $now, $now]);
        return $id;
    }

    public function updateBackup(string $id, string $state, ?string $message = null): void
    {
        $this->store->run('UPDATE backups SET state=?,message=?,updated=? WHERE id=?', [$state, $message, time(), $id]);
    }

    public function updateRestore(string $id, string $state, ?string $message = null): void
    {
        $this->store->run('UPDATE restores SET state=?,message=?,updated=? WHERE id=?', [$state, $message, time(), $id]);
    }

    public function assertArtifact(array $backup, array $allowedStates = ['verified']): array
    {
        if (!in_array($backup['state'], $allowedStates, true)) throw new InvalidArgumentException('Cadangan ini tidak tersedia.');
        $id = $backup['id'];
        $path = $this->store->path("$id/backup.sql");
        $manifest = $this->store->readJson("$id/manifest.json");
        if (($manifest['id'] ?? null) !== $id || ($manifest['installation'] ?? null) !== $this->store->config['installation']
            || ($manifest['source'] ?? null) !== $this->store->config['uuid'] || ($manifest['database'] ?? null) !== $this->store->config['database']
            || ($manifest['sha256'] ?? null) !== $backup['sha256'] || (int)($manifest['bytes'] ?? 0) !== (int)$backup['bytes']) {
            throw new RuntimeException('Identitas berkas backup berbeda.');
        }
        PayrollBackupMysql::assertChecksum($path, $backup['sha256']);
        return [$path, $manifest];
    }

    public function stageRestore(array $file, int $actor, bool $httpUpload = true): array
    {
        $path = $file['tmp_name'] ?? null;
        $name = $file['name'] ?? null;
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path)
            || !is_string($name) || !preg_match('/\.sql$/iD', $name) || !is_file($path)
            || ($httpUpload && !is_uploaded_file($path)) || (!$httpUpload && PHP_SAPI !== 'cli')
            || filesize($path) > self::MAX_UPLOAD || filesize($path) < 100) {
            throw new InvalidArgumentException('Pilih satu file SQL yang berhasil diunggah, maksimal 100 MiB.');
        }
        $sha256 = hash_file('sha256', $path);
        $backup = $this->store->run("SELECT * FROM backups WHERE sha256=? AND state='verified' ORDER BY created DESC LIMIT 1", [$sha256])->fetch();
        if (!$backup) throw new InvalidArgumentException('Pilih file SQL dari riwayat cadangan terverifikasi di instalasi ini.');
        $id = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $lock = $this->store->lock($backup['id'] . '/archive.lock', LOCK_SH);
        try {
            $this->store->transaction(function () use ($path, $backup, $actor, $id, $token, $httpUpload): void {
                $this->expireRestores();
                if ($this->store->db->query('SELECT 1 FROM restores WHERE state IN (' . self::ACTIVE_RESTORE . ') LIMIT 1')->fetchColumn()) {
                    throw new InvalidArgumentException('Selesaikan pemulihan yang sedang berjalan.');
                }
                [, $manifest] = $this->assertArtifact($this->store->row('backups', $backup['id']));
                $this->store->jobDirectory($id, true);
                $upload = $this->store->path("$id/restore.sql");
                try {
                    if (!($httpUpload ? move_uploaded_file($path, $upload) : copy($path, $upload))) throw new RuntimeException('File SQL gagal disimpan.');
                    PayrollBackupMysql::assertChecksum($upload, $backup['sha256']);
                    $this->store->writeJson("$id/expected.json", $manifest);
                    $this->store->run("INSERT INTO restores(id,backup_id,actor,token_hash,state,created,updated) VALUES(?,?,?,?,'validating',?,?)",
                        [$id, $backup['id'], $actor, hash('sha256', $token), time(), time()]);
                } catch (Throwable $error) {
                    if (is_file($upload)) unlink($upload);
                    throw $error;
                }
            });
        } finally {
            fclose($lock);
        }
        return ['id' => $id, 'token' => $token];
    }

    public function authorizeRestore(?array $access, int $actor): ?array
    {
        if (!$access || !is_string($access['id'] ?? null) || !is_string($access['token'] ?? null)) return null;
        $row = $this->store->row('restores', $access['id']);
        if (!$row || (int)$row['actor'] !== $actor || !hash_equals($row['token_hash'], hash('sha256', $access['token']))) return null;
        return $row;
    }

    public function confirmRestore(string $id, mixed $understood, mixed $phrase): void
    {
        if ($understood !== '1' || $phrase !== 'PULIHKAN DATABASE') {
            throw new InvalidArgumentException('Centang persetujuan dan ketik PULIHKAN DATABASE.');
        }
        $this->store->transaction(function () use ($id): void {
            $job = $this->store->row('restores', $id);
            if (in_array($job['state'], ['queued','safety','restoring','auditing','completed'], true)) return;
            if ($job['state'] !== 'ready' || (int)$job['expires'] <= time()) {
                throw new InvalidArgumentException('Pemeriksaan telah kedaluwarsa. Unggah ulang file SQL.');
            }
            $this->updateRestore($id, 'queued');
        });
    }

    public function cancelRestore(string $id): void
    {
        $this->store->transaction(function () use ($id): void {
            if ($this->store->row('restores', $id)['state'] !== 'ready') {
                throw new InvalidArgumentException('Pemeriksaan ini sudah berubah.');
            }
            $this->updateRestore($id, 'cancelled');
            $this->deleteUpload($id);
        });
    }

    public function expireRestores(): void
    {
        $expired = $this->store->run("SELECT id FROM restores WHERE state='ready' AND expires<=?", [time()])->fetchAll();
        foreach ($expired as $row) {
            $this->updateRestore($row['id'], 'expired');
            $this->deleteUpload($row['id']);
        }
    }

    public function deleteUpload(string $id): void
    {
        $path = $this->store->path("$id/restore.sql");
        if (is_file($path)) unlink($path);
    }

    public function dispatch(?string $recover = null): void
    {
        $launcher = BASE_PATH . '/scripts/start-payroll-backup.ps1';
        $arguments = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', $launcher, '-PhpExecutable', $this->store->config['php']];
        if ($recover !== null) array_push($arguments, '-Recover', $recover);
        $process = proc_open($arguments, [0 => ['pipe','r'], 1 => ['file', $this->store->path('dispatch.log'), 'ab'],
            2 => ['file', $this->store->path('dispatch.log'), 'ab']], $pipes, BASE_PATH, null, ['bypass_shell'=>true, 'create_no_window'=>true]);
        if (!is_resource($process)) throw new RuntimeException('Worker backup belum dapat dimulai.');
        fclose($pipes[0]);
        if (proc_close($process) !== 0) throw new RuntimeException('Worker backup belum dapat dimulai.');
    }

    public function prune(bool $resumeOnly = false): void
    {
        $cutoff = PayrollBackupStore::now()->modify('-' . (int)$this->store->settings()['retention_days'] . ' days')->getTimestamp();
        $query = $resumeOnly ? "state='expiring'" : "(state='expiring' OR (state='verified' AND kind IN ('scheduled','catchup') AND created<?))";
        $jobs = $this->store->run("SELECT * FROM backups WHERE $query", $resumeOnly ? [] : [$cutoff])->fetchAll();
        foreach ($jobs as $backup) {
            $id = $backup['id'];
            $lock = $this->store->lock("$id/archive.lock", LOCK_EX | LOCK_NB);
            if (!$lock) continue;
            try {
                $path = $this->store->path("$id/backup.sql");
                if ($backup['state'] === 'verified' || is_file($path)) {
                    $this->assertArtifact($backup, ['verified', 'expiring']);
                    $this->updateBackup($id, 'expiring');
                    if (!unlink($path)) throw new RuntimeException('Cadangan kedaluwarsa belum dapat dibersihkan.');
                }
                $this->updateBackup($id, 'expired');
            } catch (Throwable $error) {
                $this->store->writeJson("$id/retention-error.json", ['error' => $error->getMessage()]);
            } finally {
                fclose($lock);
            }
        }
    }
}
