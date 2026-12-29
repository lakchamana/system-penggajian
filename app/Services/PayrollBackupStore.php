<?php
declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

final class PayrollBackupStore
{
    public readonly PDO $db;
    public readonly array $config;

    public static function open(bool $setup = false): ?self
    {
        $root = self::directory();
        if (!$setup && !is_file($root . '/config.json')) {
            if (is_file($root . '/state.sqlite')) throw new RuntimeException('Konfigurasi backup tidak tersedia.');
            if (is_dir($root) && !is_readable($root)) throw new RuntimeException('Penyimpanan backup tidak dapat dibaca.');
            return null;
        }
        return new self($root, $setup);
    }

    public static function directory(): string
    {
        $database = $_ENV['DB_DATABASE'] ?? 'penggajian';
        $suffix = preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $database) ? $database : 'invalid';
        return rtrim($_ENV['PAYROLL_BACKUP_ROOT'] ?? dirname(BASE_PATH, 2) . '/data/payroll-backup/' . $suffix, '/\\');
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    }

    private function __construct(public readonly string $root, bool $setup)
    {
        $configPath = $this->path('config.json');
        $database = $_ENV['DB_DATABASE'] ?? 'penggajian';
        $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $port = (int)($_ENV['DB_PORT'] ?? 3306);
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $database) || !in_array($host, ['127.0.0.1', 'localhost'], true) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Backup memerlukan database MySQL lokal yang valid.');
        }
        if ($setup && !is_file($configPath)) {
            $mysql = realpath($_ENV['PAYROLL_BACKUP_MYSQL_BIN'] ?? '');
            $php = realpath(PHP_BINARY);
            if (!$mysql || !$php || !is_file($mysql . '/mysqld.exe') || !is_file($mysql . '/mysqldump.exe') || !is_file($mysql . '/mysql.exe')) {
                throw new RuntimeException('Executable PHP atau MySQL tidak ditemukan.');
            }
            $identity = PayrollBackupMysql::identity(PayrollBackupMysql::connect($host, $port, $database));
            $this->writeJson('config.json', [
                'installation' => bin2hex(random_bytes(16)), 'project' => self::normalize(BASE_PATH),
                'database' => $database, 'host' => $host, 'port' => $port, ...$identity,
                'php' => $php, 'mysql' => $mysql, 'created' => self::now()->getTimestamp(),
            ]);
        }
        $this->config = $this->readJson('config.json');
        foreach (['project' => self::normalize(BASE_PATH), 'database' => $database, 'host' => $host, 'port' => $port] as $key => $value) {
            if (($this->config[$key] ?? null) !== $value) throw new RuntimeException('Konfigurasi backup tidak cocok dengan instalasi Penggajian.');
        }
        $state = $this->path('state.sqlite');
        foreach (['state.sqlite-wal', 'state.sqlite-shm', 'state.sqlite-journal'] as $file) $this->path($file);
        if (!$setup && !is_file($state)) throw new RuntimeException('Penyimpanan riwayat backup tidak tersedia.');
        $this->db = new PDO('sqlite:' . $state, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        if ($setup) $this->initialize();
    }

    private function initialize(): void
    {
        $this->db->exec('PRAGMA journal_mode=WAL');
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS settings (
                id INTEGER PRIMARY KEY CHECK (id=1), daily_time TEXT NOT NULL DEFAULT '18:00',
                retention_days INTEGER NOT NULL DEFAULT 90, version INTEGER NOT NULL DEFAULT 1,
                schedule_start INTEGER NOT NULL, generation TEXT NOT NULL DEFAULT '0',
                maintenance TEXT, heartbeat INTEGER
            );
            CREATE TABLE IF NOT EXISTS backups (
                id TEXT PRIMARY KEY, kind TEXT NOT NULL, state TEXT NOT NULL, slot TEXT,
                request_key TEXT UNIQUE, created INTEGER NOT NULL, updated INTEGER NOT NULL,
                sha256 TEXT, bytes INTEGER, message TEXT
            );
            CREATE TABLE IF NOT EXISTS restores (
                id TEXT PRIMARY KEY, backup_id TEXT NOT NULL, actor INTEGER NOT NULL,
                token_hash TEXT NOT NULL, state TEXT NOT NULL, created INTEGER NOT NULL,
                updated INTEGER NOT NULL, expires INTEGER, safety_id TEXT, message TEXT
            );
            SQL);
        $this->run('INSERT OR IGNORE INTO settings(id,schedule_start) VALUES(1,?)', [$this->config['created']]);
        foreach (['requests.lock', 'worker.lock'] as $file) {
            $handle = fopen($this->path($file), 'c');
            if (!$handle) throw new RuntimeException('Penguncian backup belum siap.');
            fclose($handle);
        }
    }

    public function run(string $sql, array $values = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    public function transaction(callable $work): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function settings(): array
    {
        return $this->db->query('SELECT * FROM settings WHERE id=1')->fetch()
            ?: throw new RuntimeException('Pengaturan backup belum siap.');
    }

    public function assertSource(PDO $db): void
    {
        if ($db->query('SELECT DATABASE()')->fetchColumn() !== $this->config['database']
            || PayrollBackupMysql::identity($db) !== ['uuid'=>$this->config['uuid'], 'datadir'=>$this->config['datadir']]) {
            throw new RuntimeException('Identitas MySQL penggajian berubah.');
        }
    }

    public function row(string $table, string $id): ?array
    {
        if (!in_array($table, ['backups', 'restores'], true) || !self::validId($id)) return null;
        return $this->run("SELECT * FROM $table WHERE id=?", [$id])->fetch() ?: null;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }

    public function jobDirectory(string $id, bool $create = false): string
    {
        if (!self::validId($id)) throw new RuntimeException('ID pekerjaan tidak valid.');
        $directory = $this->path($id);
        if ($create && !mkdir($directory, 0700) && !is_dir($directory)) throw new RuntimeException('Folder pekerjaan tidak tersedia.');
        return $this->path($id);
    }

    public function lock(string $name, int $mode, bool $existing = false): mixed
    {
        $handle = @fopen($this->path($name), $existing ? 'rb' : 'c+b');
        if (!$handle) throw new RuntimeException('Penguncian backup tidak tersedia.');
        if (flock($handle, $mode)) return $handle;
        fclose($handle);
        return null;
    }

    public function path(string $relative): string
    {
        if (!preg_match('~^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*$~D', $relative) || in_array('.', explode('/', $relative), true) || in_array('..', explode('/', $relative), true)) {
            throw new RuntimeException('Lokasi backup tidak valid.');
        }
        $resolved = realpath($this->root);
        $base = self::normalize($this->root);
        $www = self::normalize(dirname(BASE_PATH));
        $site = self::normalize(BASE_PATH);
        if (!$resolved || self::normalize($resolved) !== $base || $base === $www || $base === $site || str_starts_with($base, $www . '/') || str_starts_with($base, $site . '/')) {
            throw new RuntimeException('Folder backup harus berada di luar folder web.');
        }
        $path = $resolved;
        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;
            $target = realpath($path);
            if (is_link($path) || ($target !== false && self::normalize($target) !== self::normalize($path))) {
                throw new RuntimeException('Folder backup tidak boleh memakai tautan.');
            }
        }
        return $path;
    }

    public static function normalize(string $path): string
    {
        return strtolower(rtrim(str_replace('\\', '/', $path), '/'));
    }

    public function readJson(string $relative): array
    {
        $path = $this->path($relative);
        if (!is_file($path)) throw new RuntimeException('Bukti backup tidak ditemukan.');
        return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    }

    public function writeJson(string $relative, array $value): void
    {
        $target = $this->path($relative);
        $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            if (file_put_contents($temporary, $json, LOCK_EX) !== strlen($json) || !rename($temporary, $target)) {
                throw new RuntimeException('Status backup tidak dapat disimpan.');
            }
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
    }
}
