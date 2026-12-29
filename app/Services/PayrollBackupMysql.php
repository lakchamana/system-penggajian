<?php
declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

final class PayrollBackupMysql
{
    public function __construct(private readonly PayrollBackupStore $store) {}

    public static function connect(string $host, int $port, string $database = '', ?string $user = null, ?string $password = null): PDO
    {
        $dsn = "mysql:host=$host;port=$port;charset=utf8mb4" . ($database === '' ? '' : ";dbname=$database");
        $db = new PDO($dsn, $user ?? ($_ENV['DB_USERNAME'] ?? 'root'), $password ?? ($_ENV['DB_PASSWORD'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3,
        ]);
        $db->exec("SET time_zone='+07:00'");
        return $db;
    }

    public static function identity(PDO $db): array
    {
        $identity = $db->query('SELECT @@server_uuid AS uuid, @@datadir AS datadir')->fetch();
        if (!$identity || !$identity['uuid'] || !$identity['datadir']) throw new RuntimeException('Identitas MySQL tidak tersedia.');
        return ['uuid' => strtolower($identity['uuid']), 'datadir' => PayrollBackupStore::normalize($identity['datadir'])];
    }

    public function source(): PDO
    {
        $config = $this->store->config;
        $db = self::connect($config['host'], $config['port'], $config['database']);
        $this->store->assertSource($db);
        return $db;
    }

    public static function schema(PDO $db): array
    {
        $tables = $db->query('SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll();
        if (!$tables) throw new RuntimeException('Database Penggajian kosong atau belum diinstal.');
        foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA'] as $objects => $schema) {
            if ($db->query("SELECT COUNT(*) FROM information_schema.$objects WHERE $schema=DATABASE()")->fetchColumn() > 0) {
                throw new RuntimeException('Database memuat objek MySQL di luar skema backup Penggajian.');
            }
        }
        $signature = [];
        foreach ($tables as $table) {
            $name = $table['TABLE_NAME'];
            if ($table['TABLE_TYPE'] !== 'BASE TABLE' || $table['ENGINE'] !== 'InnoDB' || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                throw new RuntimeException('Backup Penggajian memerlukan tabel InnoDB.');
            }
            $definition = $db->query("SHOW CREATE TABLE `$name`")->fetch(PDO::FETCH_NUM)[1];
            $definition = preg_replace('/\sAUTO_INCREMENT=\d+/', '', $definition);
            if (preg_match('/DEFAULT CHARSET=([a-z0-9_]+) COLLATE=([a-z0-9_]+)/i', $definition, $defaults)) {
                $definition = str_replace(' CHARACTER SET ' . $defaults[1] . ' COLLATE ' . $defaults[2], ' COLLATE ' . $defaults[2], $definition);
            }
            $signature[$name] = hash('sha256', $definition);
        }
        if (!isset($signature['app_users'], $signature['penghasilan'], $signature['karyawan'])) {
            throw new RuntimeException('Skema Penggajian belum lengkap.');
        }
        return $signature;
    }

    public static function fingerprints(PDO $db): array
    {
        $rows = [];
        foreach (LegacyMigrationBackup::snapshot($db) as $table => $snapshot) {
            $rows[$table] = [$snapshot['rows'], $snapshot['sha256']];
        }
        return $rows;
    }

    public static function assertActor(PDO $db, int $actor): void
    {
        $query = $db->prepare("SELECT 1 FROM app_users WHERE id=? AND role='superadmin' AND is_active=1");
        $query->execute([$actor]);
        if (!$query->fetchColumn()) throw new RuntimeException('Superadmin pemohon sudah tidak aktif.');
    }

    public static function assertRecoverableAccounts(PDO $db): void
    {
        if (!$db->query("SELECT 1 FROM app_users WHERE role='superadmin' AND is_active=1 LIMIT 1")->fetchColumn()) {
            throw new RuntimeException('Cadangan tidak memiliki superadmin aktif.');
        }
        $vault = new EmployeePasswordVault();
        foreach ($db->query("SELECT id,password_encrypted FROM app_users WHERE password_encrypted IS NOT NULL AND password_encrypted <> ''") as $account) {
            $vault->decrypt((int)$account['id'], $account['password_encrypted']);
        }
    }

    public function assertRestoreRights(PDO $db): void
    {
        $required = ['SELECT', 'INSERT', 'CREATE', 'DROP', 'REFERENCES'];
        $available = [];
        $database = preg_quote($this->store->config['database'], '/');
        foreach ($db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (preg_match('/^GRANT (.+) ON (?:\*\.\*|\x60'.$database.'\x60\.\*) TO /', $grant, $match)) {
                if ($match[1] === 'ALL PRIVILEGES') return;
                $available = array_merge($available, explode(', ', $match[1]));
            }
        }
        if (array_diff($required, $available)) throw new RuntimeException('Akun MySQL belum memiliki izin pemulihan.');
    }

    public function dump(string $id): array
    {
        $directory = $this->store->jobDirectory($id);
        $db = $this->source();
        $schema = self::schema($db);
        $estimated = (int)$db->query('SELECT COALESCE(SUM(data_length+index_length),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn();
        if ((int)disk_free_space($directory) < max(512 * 1024 * 1024, $estimated * 4)) {
            throw new RuntimeException('Ruang disk tidak cukup untuk backup dan pemeriksaan.');
        }
        $fingerprints = self::fingerprints($db);
        $partial = $this->store->path("$id/backup.partial");
        try {
            $this->withCredentials($directory, function (string $defaults) use ($directory, $partial): void {
                $this->runProcess([
                    $this->binary('mysqldump'), "--defaults-file=$defaults",
                    '--single-transaction', '--quick', '--skip-lock-tables', '--skip-add-locks', '--skip-disable-keys',
                    '--skip-triggers', '--hex-blob', '--no-tablespaces', '--set-gtid-purged=OFF', '--column-statistics=0',
                    '--default-character-set=utf8mb4', "--result-file=$partial", $this->store->config['database'],
                ], "$directory/dump.log");
            });
            if (!is_file($partial) || filesize($partial) < 100 || self::schema($db) !== $schema || self::fingerprints($db) !== $fingerprints) {
                throw new RuntimeException('Database berubah saat dicadangkan. Coba lagi.');
            }
            $path = $this->store->path("$id/backup.sql");
            if (is_file($path) || !rename($partial, $path)) throw new RuntimeException('Berkas backup belum dapat disimpan.');
            return ['schema' => $schema, 'tables' => $fingerprints, 'sha256' => hash_file('sha256', $path), 'bytes' => filesize($path)];
        } finally {
            if (is_file($partial)) unlink($partial);
        }
    }

    public function verify(string $id, string $sql, array $expected, bool $accounts = false): void
    {
        $directory = $this->store->jobDirectory($id);
        $relative = "$id/verify-" . bin2hex(random_bytes(6));
        $instance = $this->store->path($relative);
        if (!mkdir($instance, 0700)) throw new RuntimeException('Folder pemeriksaan belum tersedia.');
        $data = $instance . '/data';
        if (!mkdir($data, 0700)) throw new RuntimeException('Folder database pemeriksaan belum tersedia.');
        $server = null;
        $isolated = null;
        $stopped = true;
        try {
            $binary = $this->binary('mysqld');
            $base = dirname($this->store->config['mysql']);
            $common = [$binary, '--no-defaults', "--basedir=$base", "--datadir=$data"];
            $this->runProcess([...$common, '--initialize-insecure'], "$directory/verify-init.log", 180);
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            if (!$socket) throw new RuntimeException('Port pemeriksaan belum tersedia.');
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $port = (int)substr((string)$address, strrpos((string)$address, ':') + 1);
            $password = bin2hex(random_bytes(32));
            $init = $instance . '/init.sql';
            $initSql = "ALTER USER 'root'@'localhost' IDENTIFIED BY '$password';\n"
                . "CREATE USER 'root'@'127.0.0.1' IDENTIFIED BY '$password';\n"
                . "GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;\n";
            if (file_put_contents($init, $initSql, LOCK_EX) !== strlen($initSql)) throw new RuntimeException('Konfigurasi pemeriksaan belum tersedia.');
            $server = $this->startProcess([...$common, "--port=$port", '--bind-address=127.0.0.1', '--mysqlx=0',
                '--skip-log-bin', '--skip-name-resolve', '--event-scheduler=OFF', '--secure-file-priv=NULL',
                '--local-infile=0', '--performance-schema=OFF', '--innodb-buffer-pool-size=64M',
                '--innodb-redo-log-capacity=64M', "--init-file=$init"], "$directory/verify-server.log");
            $stopped = false;
            $deadline = microtime(true) + 35;
            do {
                if (!proc_get_status($server)['running']) throw new RuntimeException('MySQL pemeriksaan gagal dimulai.');
                try { $isolated = self::connect('127.0.0.1', $port, '', 'root', $password); } catch (\PDOException) { usleep(250000); }
            } while ($isolated === null && microtime(true) < $deadline);
            if (!$isolated) throw new RuntimeException('MySQL pemeriksaan belum siap.');
            $identity = self::identity($isolated);
            if ($identity['datadir'] !== PayrollBackupStore::normalize($data) || $identity['uuid'] === $this->store->config['uuid']) {
                $isolated = null;
                throw new RuntimeException('Identitas MySQL pemeriksaan tidak terisolasi.');
            }
            $database = $this->store->config['database'];
            $collation = $this->source()->query('SELECT @@collation_database')->fetchColumn();
            if (!is_string($collation) || !preg_match('/^utf8mb4_[a-z0-9_]+$/D', $collation)) throw new RuntimeException('Kolasi database Penggajian tidak didukung.');
            $isolated->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE $collation");
            $isolated->exec("USE `$database`");
            $this->withCredentials($instance, function (string $defaults) use ($database, $directory, $sql, $expected): void {
                self::assertChecksum($sql, $expected['sha256']);
                $this->import($defaults, $database, $sql, "$directory/verify-import.log");
            }, $port, $password);
            $this->checkResult($isolated, $expected, $accounts);
        } finally {
            if (is_resource($server)) {
                if ($isolated) {
                    try { $isolated->exec('SHUTDOWN'); } catch (Throwable) { /* A successful shutdown can close the connection first. */ }
                }
                $isolated = null;
                $deadline = microtime(true) + 12;
                while (proc_get_status($server)['running'] && microtime(true) < $deadline) usleep(200000);
                if (proc_get_status($server)['running']) proc_terminate($server);
                $deadline = microtime(true) + 5;
                while (proc_get_status($server)['running'] && microtime(true) < $deadline) usleep(200000);
                $stopped = !proc_get_status($server)['running'];
                if ($stopped) proc_close($server);
            }
            if ($stopped) $this->removeInstance($instance);
        }
        if (!$stopped) throw new RuntimeException('MySQL pemeriksaan belum berhenti.');
    }

    public function replace(string $id, string $sql, array $expected, ?callable $imported = null): void
    {
        $directory = $this->store->jobDirectory($id);
        $db = $this->source();
        $client = (int)$db->query('SELECT CONNECTION_ID()')->fetchColumn();
        $importLog = "$directory/restore-import.log";
        $oldConnection = is_file($importLog) ? (int)strtok((string)file_get_contents($importLog, length: 32), "\r\n") : 0;
        $deadline = microtime(true) + 15;
        do {
            $busy = false;
            foreach ($db->query('SHOW FULL PROCESSLIST') as $connection) {
                if ((int)$connection['Id'] !== $client && ((int)$connection['Id'] === $oldConnection
                    || ($connection['db'] === $this->store->config['database'] && $connection['Command'] !== 'Sleep'))) {
                    $busy = true;
                    break;
                }
            }
            if (!$busy) break;
            usleep(250000);
        } while (microtime(true) < $deadline);
        if ($busy) throw new RuntimeException('Masih ada klien yang memakai database Penggajian.');
        self::assertChecksum($sql, $expected['sha256']);
        $this->withCredentials($directory, fn (string $defaults) => $this->importOperational($defaults, $sql, $importLog));
        if ($imported) $imported();
        $this->checkResult($db, $expected, true);
    }

    public static function assertChecksum(string $file, string $hash): void
    {
        if (!is_file($file) || is_link($file) || !hash_equals($hash, (string)hash_file('sha256', $file))) {
            throw new RuntimeException('Checksum berkas backup berbeda.');
        }
    }

    private function checkResult(PDO $db, array $expected, bool $accounts): void
    {
        if (self::schema($db) !== $expected['schema'] || self::fingerprints($db) !== $expected['tables']) {
            throw new RuntimeException('Isi atau skema hasil pemulihan berbeda dari cadangan.');
        }
        if ($accounts) self::assertRecoverableAccounts($db);
    }

    private function import(string $defaults, string $database, string $sql, string $log): void
    {
        $this->runProcess($this->importArgs($defaults, $database), $log, input: $sql);
    }

    private function importOperational(string $defaults, string $sql, string $log): void
    {
        $input = fopen($sql, 'rb');
        if (!$input) throw new RuntimeException('Berkas impor belum dapat dibaca.');
        try {
            $process = proc_open($this->importArgs($defaults, $this->store->config['database']),
                [0=>['pipe','r'], 1=>['file',$log,'wb'], 2=>['file',$log.'.err','ab']],
                $pipes, BASE_PATH, null, ['bypass_shell'=>true]);
            if (!is_resource($process)) throw new RuntimeException('Proses impor belum dapat dimulai.');
            try {
                // Record the session before sending SQL so recovery can wait for a surviving client.
                fwrite($pipes[0], "SELECT CONNECTION_ID();\n");
                fflush($pipes[0]);
                $deadline = microtime(true) + 10;
                do {
                    $session = trim((string)file_get_contents($log, length: 32));
                    if (ctype_digit($session)) break;
                    usleep(125000);
                } while (microtime(true) < $deadline);
                if (!ctype_digit($session)) throw new RuntimeException('ID klien impor belum tersedia.');
                if (stream_copy_to_stream($input, $pipes[0]) !== filesize($sql)) {
                    throw new RuntimeException('Berkas impor belum lengkap.');
                }
            } finally {
                fclose($pipes[0]);
                $this->waitForProcess($process, 1800);
            }
        } finally {
            fclose($input);
        }
    }

    private function importArgs(string $defaults, string $database): array
    {
        return [$this->binary('mysql'), "--defaults-file=$defaults", '--binary-mode', '--local-infile=0',
            '--batch', '--unbuffered', '--skip-column-names', '--default-character-set=utf8mb4', '--max-allowed-packet=1G', "--database=$database"];
    }

    private function binary(string $name): string
    {
        $binary = $this->store->config['mysql'] . "/$name.exe";
        if (!is_file($binary)) throw new RuntimeException("Executable $name tidak tersedia.");
        return $binary;
    }

    private function withCredentials(string $directory, callable $work, ?int $port = null, ?string $password = null): void
    {
        $path = $directory . '/client-' . bin2hex(random_bytes(8)) . '.cnf';
        $values = [
            'host' => $port ? '127.0.0.1' : $this->store->config['host'],
            'port' => (string)($port ?? $this->store->config['port']),
            'user' => $port ? 'root' : ($_ENV['DB_USERNAME'] ?? 'root'),
            'password' => $password ?? ($_ENV['DB_PASSWORD'] ?? ''),
        ];
        $contents = "[client]\nprotocol=TCP\n";
        foreach ($values as $key => $value) {
            if (preg_match('/[\x00\r\n]/', $value)) throw new RuntimeException('Konfigurasi MySQL tidak valid.');
            $contents .= $key . '="' . addcslashes($value, '\\"') . "\"\n";
        }
        try {
            if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) throw new RuntimeException('Konfigurasi MySQL sementara gagal ditulis.');
            $work($path);
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    private function startProcess(array $args, string $log, ?string $input = null): mixed
    {
        $process = proc_open($args, [0 => $input ? ['file', $input, 'rb'] : ['pipe', 'r'],
            1 => ['file', $log, 'ab'], 2 => ['file', $log, 'ab']], $pipes, BASE_PATH, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new RuntimeException('Proses MySQL tidak dapat dimulai.');
        if ($input === null) fclose($pipes[0]);
        return $process;
    }

    private function runProcess(array $args, string $log, int $timeout = 1800, ?string $input = null): void
    {
        $this->waitForProcess($this->startProcess($args, $log, $input), $timeout);
    }

    private function waitForProcess(mixed $process, int $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) usleep(125000);
        if ($status['running']) proc_terminate($process);
        proc_close($process);
        if ($status['running'] || $status['exitcode'] !== 0) throw new RuntimeException('Perintah MySQL gagal. Periksa log privat pekerjaan.');
    }

    private function removeInstance(string $directory): void
    {
        $root = realpath($directory);
        $parent = realpath(dirname($directory));
        if (!$root || !$parent || !str_starts_with(PayrollBackupStore::normalize($root), PayrollBackupStore::normalize($parent) . '/verify-')
            || PayrollBackupStore::normalize($root) !== PayrollBackupStore::normalize($directory)) {
            throw new RuntimeException('Folder pemeriksaan tidak cocok.');
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $resolved = $item->getRealPath();
            if ($item->isLink() || !$resolved || PayrollBackupStore::normalize($path) !== PayrollBackupStore::normalize($resolved)) {
                throw new RuntimeException('Folder pemeriksaan berisi tautan.');
            }
            if ($item->isDir()) rmdir($path); else unlink($path);
        }
        if (!rmdir($root)) throw new RuntimeException('Folder pemeriksaan belum dapat dibersihkan.');
    }
}
