<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\{Controller, Database};
use App\Services\{PayrollBackups, PayrollBackupStore};
use InvalidArgumentException;
use Throwable;

final class BackupController extends Controller
{
    public function index(): void
    {
        $store = PayrollBackupStore::open();
        $this->checkSource($store);
        $backup = $store ? new PayrollBackups($store) : null;
        $access = $_SESSION['payroll_restore'] ?? null;
        $actor = (int)$_SESSION['user']['id'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->validateCsrf();
            if (!$backup) $this->fail('Layanan backup belum dipasang.', 503);
            try {
                $action = $_POST['action'] ?? '';
                $redirect = '/backup';
                switch ($action) {
                    case 'settings':
                        $backup->saveSettings($_POST['daily_time'] ?? null, $_POST['retention_days'] ?? null, $_POST['version'] ?? null);
                        flash('success', 'Pengaturan backup disimpan.', false);
                        break;
                    case 'backup':
                        $backup->queueManual($_POST['request_key'] ?? null);
                        $backup->dispatch();
                        break;
                    case 'inspect':
                        $file = $_FILES['sql'] ?? [];
                        if (!is_array($file)) throw new InvalidArgumentException('Pilih satu file SQL.');
                        $_SESSION['payroll_restore'] = $backup->stageRestore($file, $actor);
                        $backup->dispatch();
                        $redirect = '/backup/progres';
                        break;
                    case 'confirm':
                    case 'cancel':
                        $row = $backup->authorizeRestore($access, $actor);
                        if (!$row) throw new InvalidArgumentException('Buka kembali pemeriksaan pemulihan.');
                        if ($action === 'cancel') {
                            $backup->cancelRestore($row['id']);
                            unset($_SESSION['payroll_restore']);
                            break;
                        }
                        $backup->confirmRestore($row['id'], $_POST['understood'] ?? null, $_POST['confirmation'] ?? null);
                        $backup->dispatch();
                        $redirect = '/backup/progres';
                        break;
                    default:
                        throw new InvalidArgumentException('Tindakan backup tidak dikenal.');
                }
                redirect($redirect);
            } catch (InvalidArgumentException $error) {
                flash('warning', $error->getMessage(), false);
            } catch (Throwable $error) {
                error_log('Aksi backup gagal: ' . $error->getMessage());
                flash('warning', 'Proses belum dapat dimulai. Periksa layanan backup di server lalu coba kembali.', false);
            }
            redirect('/backup');
        }

        $settings = $store?->settings();
        $jobs = $store?->db->query('SELECT id,kind,state,bytes,created,message FROM backups ORDER BY created DESC,id DESC LIMIT 100')->fetchAll() ?? [];
        $ready = $backup?->authorizeRestore($access, $actor);
        $restoreActive = $ready && in_array($ready['state'], ['validating','ready','queued','safety','restoring','auditing','rolling_back','recovery_required'], true);
        $this->view('backup', [
            'title' => 'Backup & Restore', 'section' => 'Pengaturan', 'settings' => $settings, 'jobs' => $jobs,
            'nextSchedule' => $backup?->nextSchedule(PayrollBackupStore::now()), 'restoreActive' => $restoreActive,
            'backupActive' => (bool)array_filter($jobs, static fn (array $job): bool => in_array($job['state'], ['queued','dumping','verifying'], true)),
        ]);
    }

    public function progress(bool $json): void
    {
        if ($json && $_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Allow: GET');
            $this->fail('Metode tidak tersedia.', 405);
        }
        $store = PayrollBackupStore::open();
        $backup = $store ? new PayrollBackups($store) : null;
        $job = $backup?->authorizeRestore($_SESSION['payroll_restore'] ?? null, (int)($_SESSION['user']['id'] ?? 0));
        if (!$job) $this->fail('Progres pemulihan hanya tersedia di sesi yang memulainya.', 404);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->validateCsrf();
            $action = $_POST['action'] ?? null;
            if ($action === 'recover' && $job['state'] === 'recovery_required' && $store->settings()['maintenance'] === $job['id']) {
                try { $backup->dispatch($job['id']); }
                catch (Throwable $error) { $this->fail('Worker belum dapat dimulai. Jalankan pemulihan pengaman dari server.', 503); }
            } elseif ($action === 'retry' && in_array($job['state'], ['validating','queued','safety','restoring','auditing','rolling_back'], true)) {
                try { $backup->dispatch(); }
                catch (Throwable $error) { $this->fail('Worker belum dapat dimulai. Periksa layanan backup di server.', 503); }
            } else {
                $this->fail('Tindakan ini tidak tersedia untuk status pemulihan sekarang.', 409);
            }
            redirect('/backup/progres');
        }
        if ($job['state'] === 'ready' && $job['expires'] <= time()) $job['state'] = 'expired';
        if ($json) {
            session_write_close();
            json_response(['state'=>$job['state'], 'updated'=>(int)$job['updated']]);
        }
        $source = $store->row('backups', $job['backup_id']);
        $this->view('backup-progress', ['title'=>'Pemulihan Database', 'job'=>$job, 'source'=>$source], false);
    }

    public function download(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Allow: GET');
            $this->fail('Metode tidak tersedia.', 405);
        }
        $id = $_GET['id'] ?? null;
        $store = PayrollBackupStore::open();
        $job = $store && is_string($id) ? $store->row('backups', $id) : null;
        $this->checkSource($store);
        if (!$job) $this->fail('Cadangan tidak ditemukan.', 404);
        if (in_array($job['state'], ['expired','expiring'], true)) $this->fail('Cadangan sudah kedaluwarsa.', 410);
        if ($job['state'] !== 'verified') $this->fail('Cadangan belum terverifikasi.', 409);
        $lock = null;
        try {
            $lock = $store->lock("$id/archive.lock", LOCK_SH);
            $job = $store->row('backups', $id);
            if ($job['state'] !== 'verified') $this->fail('Cadangan sudah kedaluwarsa.', 410);
            [$path] = (new PayrollBackups($store))->assertArtifact($job);
            $file = fopen($path, 'rb');
            if (!$file) throw new \RuntimeException('File backup tidak dapat dibuka.');
            session_write_close();
            $name = 'Penggajian_' . date('Ymd_His', (int)$job['created']) . '_' . substr($id, 0, 8) . '.sql';
            header('Content-Type: application/sql');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Content-Length: ' . (int)$job['bytes']);
            fpassthru($file);
            fclose($file);
        } catch (Throwable $error) {
            error_log('Unduhan backup gagal: ' . $error->getMessage());
            $this->fail('File cadangan gagal diperiksa. Buat cadangan baru atau periksa penyimpanan di server.', 409);
        } finally {
            if ($lock) fclose($lock);
        }
    }

    private function fail(string $message, int $status): never
    {
        if (expects_json()) json_response(['error' => $message], $status);
        http_response_code($status);
        $this->view('error', ['errorMessage' => $message], false);
        exit;
    }

    private function checkSource(?PayrollBackupStore $store): void
    {
        try {
            $store?->assertSource(Database::connection());
        } catch (Throwable $error) {
            error_log('Identitas backup gagal diperiksa: ' . $error->getMessage());
            $this->fail('Database saat ini berbeda dari konfigurasi cadangan di server.', 503);
        }
    }
}
