<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use PDO;
use PDOException;
use PDOStatement;
use Pdo\Mysql;
use RuntimeException;

/**
 * Database access. The connection is opened on the first query, so requests that don't touch the
 * database don't need one. Rows are arrays by column name with native types: INT columns and COUNT()
 * are ints, but SUM() and DECIMAL columns come back as strings.
 *
 * The session runs in UTC: TIMESTAMP columns, NOW() and FROM_UNIXTIME()/UNIX_TIMESTAMP() don't depend on
 * the server's time zone and have no daylight saving gaps or repeated hours. Convert to local time in PHP.
 */
final class Database
{
    private ?PDO $connection = null;

    /**
     * @param array{host: string, port: int, name: string, user: string, pass: string, sslCaFile: ?string} $settings
     *        sslCaFile: verify the server's certificate with this CA file; null for an unencrypted connection
     */
    public function __construct(private readonly array $settings)
    {
    }

    /**
     * DB_HOST, DB_PORT (default 3306), DB_NAME, DB_USER, DB_PASS; DB_SSL=1 encrypts the connection (not to
     * localhost), verified with DB_SSL_CA_FILE (default: the system's CA bundle).
     *
     * @param array<string, mixed> $env
     */
    public static function fromEnv(array $env): self
    {
        $host = (string) ($env['DB_HOST'] ?? 'localhost');
        $ssl = ($env['DB_SSL'] ?? '0') === '1' && !in_array($host, ['127.0.0.1', 'localhost'], true);
        return new self([
            'host' => $host,
            'port' => (int) ($env['DB_PORT'] ?? 0) ?: 3306,
            'name' => (string) ($env['DB_NAME'] ?? ''),
            'user' => (string) ($env['DB_USER'] ?? ''),
            'pass' => (string) ($env['DB_PASS'] ?? ''),
            'sslCaFile' => $ssl ? (string) ($env['DB_SSL_CA_FILE'] ?? '/etc/ssl/certs/ca-certificates.crt') : null,
        ]);
    }

    /**
     * The PDO connection itself, for the session handler (Session). Everything else uses query() and friends.
     * Connects if it isn't yet.
     */
    public function pdo(): PDO
    {
        return $this->connection();
    }

    /** If the connection fails, the PDOException reaches the exception handler (logged, generic page). */
    private function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        $s = $this->settings;
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            Mysql::ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
        ];
        if ($s['sslCaFile'] !== null) {
            $options[Mysql::ATTR_SSL_CA] = $s['sslCaFile'];
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
        return $this->connection = new PDO(
            "mysql:host={$s['host']};port={$s['port']};dbname={$s['name']};charset=utf8mb4",
            $s['user'],
            $s['pass'],
            $options,
        );
    }

    /**
     * Runs a query. Pass user-supplied values as `?` parameters, never by concatenating them into $sql.
     *
     * @param list<mixed> $params
     * @throws DuplicateKeyException if it would store a value twice in a unique key
     * @throws RuntimeException if the query fails otherwise. The message contains the SQL but not the
     *         parameters (they can hold password hashes or e-mail addresses).
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        try {
            $statement = $this->connection()->prepare($sql);
            $statement->execute($params);
            return $statement;
        } catch (PDOException $e) {
            // "Duplicate entry '<value>' for key '<key>'": not the value in the message, it can be an e-mail address
            if (
                ($e->errorInfo[1] ?? null) === DuplicateKeyException::ERROR
                && preg_match("/for key '(?:[^']*\.)?([^'.]+)'$/", $e->getMessage(), $m) === 1
            ) {
                throw new DuplicateKeyException("Database query failed: duplicate entry for key '{$m[1]}' -- " . $sql, $m[1]);
            }
            throw new RuntimeException('Database query failed: ' . $e->getMessage() . ' -- ' . $sql);
        }
    }

    /**
     * Runs several statements separated by ";", e.g. a migration file (Migrations). Stops at the first one that
     * fails: the statements before it stay applied, as MariaDB commits every CREATE, ALTER and DROP immediately.
     * No parameters: only for SQL from the repository, never with user input.
     *
     * @throws RuntimeException if a statement fails
     */
    public function script(string $sql): void
    {
        try {
            $this->connection()->exec($sql);
        } catch (PDOException $e) {
            throw new RuntimeException('Database script failed: ' . $e->getMessage());
        }
    }

    /**
     * The first row, or null if there is none.
     *
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * All rows.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        return array_values(array_filter($this->query($sql, $params)->fetchAll(), is_array(...)));
    }

    /**
     * The first column of the first row, or null if there is no row.
     *
     * @param list<mixed> $params
     */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * Does the query return a row?
     *
     * @param list<mixed> $params
     */
    public function exists(string $sql, array $params = []): bool
    {
        return $this->value($sql, $params) !== null;
    }

    /** ID of the row the last INSERT created (AUTO_INCREMENT). */
    public function insertId(): int
    {
        return (int) $this->connection()->lastInsertId();
    }

    /**
     * Run $work in a transaction: committed if it returns, rolled back (and rethrown) if it throws.
     *
     * @template T
     * @param callable(self): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->connection();
        $pdo->beginTransaction();
        try {
            $result = $work($this);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
