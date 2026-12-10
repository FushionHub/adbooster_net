<?php

declare(strict_types=1);

/**
 * PDO Singleton Database Connection
 * Adsbooster.net
 */

class Database
{
    private static ?Database $instance = null;
    private ?PDO $connection = null;

    private string $host = '127.0.0.1';
    private string $port = '3306';
    private string $dbname = 'adsbooster';
    private string $charset = 'utf8mb4';
    private string $username = 'root';
    private string $password = '';

    private function __construct()
    {
        // Deployment-specific credentials: config/db.local.php returns an array
        // like ['host'=>..,'port'=>..,'dbname'=>..,'username'=>..,'password'=>..]
        // Environment variables (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS)
        // are honoured too. Defaults above are the local Laragon setup.
        $localFile = __DIR__ . '/db.local.php';
        $usedLocal = false;
        if (is_readable($localFile)) {
            $local = (static function () use ($localFile): array {
                $v = (static function () use ($localFile) {
                    return require $localFile;
                })();
                return is_array($v) ? $v : [];
            })();
            foreach (['host', 'port', 'dbname', 'username', 'password'] as $k) {
                if (isset($local[$k]) && is_string($local[$k]) && $local[$k] !== '') {
                    $this->{$k} = $local[$k];
                    $usedLocal = true;
                }
            }
        }
        $envMap = ['host' => 'DB_HOST', 'port' => 'DB_PORT', 'dbname' => 'DB_NAME', 'username' => 'DB_USER', 'password' => 'DB_PASS'];
        $usedEnv = false;
        foreach ($envMap as $prop => $env) {
            $val = getenv($env);
            if (is_string($val) && $val !== '') {
                $this->{$prop} = $val;
                $usedEnv = true;
            }
        }

        // PRODUCTION CREDENTIAL GUARD: the root/empty-password defaults are
        // for the local Laragon box ONLY. On a public host, running with no
        // explicit credentials would silently talk to a local root socket —
        // refuse loudly instead so the operator fixes the configuration.
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $isLocalHost = $host === ''
            || preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/i', $host)
            || preg_match('/\.local(:\d+)?$/i', $host)
            || preg_match('/\.test(:\d+)?$/i', $host);
        if (!$usedLocal && !$usedEnv && !$isLocalHost) {
            error_log('Database: refusing defaults (root@127.0.0.1, empty password) on a non-local host.');
            throw new \PDOException(
                'Database credentials are not configured for this host. Create config/db.local.php'
                . ' (see docs/installation.md) or set the DB_HOST / DB_NAME / DB_USER / DB_PASS environment variables.'
            );
        }

        $dsn = "mysql:host={$this->host};port={$this->port};dbname={$this->dbname};charset={$this->charset}";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 8,
        ];

        try {
            $this->connection = new PDO($dsn, $this->username, $this->password, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            throw new \PDOException(
                'Database connection failed (db=' . $this->dbname . ', user=' . $this->username
                    . '): ' . $e->getMessage(),
                (int)$e->getCode(),
                $e
            );
        }

        // Align MySQL's clock with PHP's clock.
        //
        // Every timestamp this application writes is produced by PHP
        // (date('Y-m-d H:i:s')), but several queries compare those columns
        // against the DATABASE clock (NOW(), DATE_ADD(NOW(), …)). MySQL's
        // session timezone defaults to the server's system timezone, which
        // is NOT guaranteed to match PHP's timezone — on a Windows/Laragon
        // box MySQL reports 'Argentina Standard Time' (UTC-3) while PHP
        // runs in UTC, so a row written for "now" looked three hours in
        // the future and the async worker never claimed it.
        //
        // Pinning the session timezone to PHP's current UTC offset makes
        // NOW() and date() return the same wall-clock value, so every
        // due-date comparison in the app is correct on any host.
        $this->syncSessionTimezone();
    }

    /**
     * Pin the MySQL session timezone to PHP's current UTC offset.
     *
     * Safe to call repeatedly (the long-running queue daemon calls it on
     * every pass so a DST change is picked up mid-run).
     */
    public function syncSessionTimezone(): void
    {
        $offset = date('P'); // e.g. '+00:00' / '+01:00'
        if (!preg_match('/^[+-]\d{2}:\d{2}$/', $offset)) {
            return;
        }
        try {
            $this->connection->exec("SET time_zone = '{$offset}'");
        } catch (\Throwable $e) {
            // A restricted DB user may not be allowed to SET time_zone.
            // That is not fatal: the app still works, but the due-date
            // comparisons may drift by the server offset — log it loudly.
            error_log('Database: could not pin session time_zone to ' . $offset . ': ' . $e->getMessage());
        }
    }

    /**
     * Re-apply the PHP/MySQL clock alignment (used by long-running workers).
     */
    public static function syncSessionTimezoneNow(): void
    {
        self::getInstance()->syncSessionTimezone();
    }

    /**
     * Read-only view of the active credentials — used by the schema installer
     * to open a dedicated multi-statement connection to the same database.
     */
    public function credentials(): array
    {
        return [
            'host'     => $this->host,
            'port'     => $this->port,
            'dbname'   => $this->dbname,
            'charset'  => $this->charset,
            'username' => $this->username,
            'password' => $this->password,
        ];
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection(): PDO
    {
        return $this->connection;
    }

    // ── Transaction passthroughs ────────────────────────────────────────
    // The wrapper methods above (insert/update/delete/…) all run on the SAME
    // PDO connection, so a transaction opened through these passthroughs
    // covers every db() call made between begin and commit.
    public function beginTransaction(): bool
    {
        return $this->connection->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->connection->commit();
    }

    public function rollBack(): bool
    {
        return $this->connection->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->connection->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function prepare(string $sql): PDOStatement
    {
        return $this->connection->prepare($sql);
    }

    public function lastInsertId(): string
    {
        return $this->connection->lastInsertId();
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->query($sql, $params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        return $this->fetchOne($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }

    public function insert(string $table, array $data): int
    {
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$table} ({$columns}) VALUES ({$placeholders})";
        $this->query($sql, array_values($data));
        return (int) $this->connection->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $set = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($data)));
        $sql = "UPDATE {$table} SET {$set} WHERE {$where}";
        $stmt = $this->query($sql, array_merge(array_values($data), $whereParams));
        return $stmt->rowCount();
    }

    public function delete(string $table, string $where, array $params = []): int
    {
        $sql = "DELETE FROM {$table} WHERE {$where}";
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount();
    }

    public function count(string $table, string $where = '1=1', array $params = []): int
    {
        $sql = "SELECT COUNT(*) as cnt FROM {$table} WHERE {$where}";
        $result = $this->fetchOne($sql, $params);
        return (int)($result['cnt'] ?? 0);
    }
}

function db(): Database
{
    return Database::getInstance();
}

function pdo(): PDO
{
    return Database::getInstance()->getConnection();
}

if (!class_exists('DB')) {
    class DB
    {
        public static function getConnection(): PDO
        {
            return Database::getInstance()->getConnection();
        }

        public static function getInstance(): Database
        {
            return Database::getInstance();
        }
    }
}
