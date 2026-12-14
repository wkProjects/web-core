<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use RuntimeException;

/**
 * Changes to the database schema: the files migrations/NNNN-name.sql, each applied once, in the order of their
 * names, by "bin/console db:migrate". The table schema_migrations records the applied ones.
 */
final readonly class Migrations
{
    public const string TABLE = 'schema_migrations';
    /** Four digits, a dash, lower-case words joined by dashes: 0001-add-points.sql */
    private const string NAME_PATTERN = '/^\d{4}(-[a-z0-9]+)+\.sql$/';
    /** Seconds to wait while another run (e.g. a second container) holds the lock */
    private const int LOCK_TIMEOUT = 600;

    public function __construct(private Database $db, private string $directory)
    {
    }

    /**
     * The migration files, in the order they are applied.
     *
     * @return list<string> file names
     * @throws RuntimeException for a .sql file with a different name (so it isn't silently skipped)
     */
    public function files(): array
    {
        $files = @scandir($this->directory);
        if ($files === false) {
            throw new RuntimeException("Migrations directory {$this->directory} can't be read");
        }
        $names = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, '.sql')) {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $file) !== 1) {
                throw new RuntimeException("Migration {$file}: the name must look like 0001-add-something.sql");
            }
            $names[] = $file;
        }
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return list<string> the files not applied to the database yet, in the order they will be */
    public function pending(): array
    {
        $this->createTable();
        $applied = array_map(strval(...), array_column($this->db->all('SELECT `name` FROM `' . self::TABLE . '`'), 'name'));
        return array_values(array_diff($this->files(), $applied));
    }

    /**
     * Applies the pending migrations, each recorded right after it succeeded. Stops at the first that fails, rolls
     * back any open SQL transaction on the connection before releasing the lock, and throws: DDL statements before
     * the failing statement stay applied (MariaDB commits DDL implicitly), while an uncommitted START TRANSACTION
     * block is rolled back cleanly and the migration is not recorded.
     *
     * @param (callable(string): void)|null $starting called with the file name before each migration
     * @return list<string> the applied files
     * @throws RuntimeException if called inside an active transaction or if a migration fails
     */
    public function migrate(?callable $starting = null): array
    {
        if ($this->db->pdo()->inTransaction()) {
            throw new RuntimeException('Migrations::migrate() cannot run inside an active transaction');
        }

        // Locks are server-wide: the name includes the database, apps on the same server don't wait for each other
        $lock = $this->db->value("SELECT CONCAT(DATABASE(), '.', ?)", [self::TABLE]);
        if ($this->db->value('SELECT GET_LOCK(?, ?)', [$lock, self::LOCK_TIMEOUT]) !== 1) {
            throw new RuntimeException('Another migration run holds the lock ' . $lock . ' for more than ' . self::LOCK_TIMEOUT . ' seconds');
        }
        try {
            $applied = [];
            // Only read under the lock: a run that held it may have applied some
            foreach ($this->pending() as $name) {
                if ($starting !== null) {
                    $starting($name);
                }
                $sql = file_get_contents($this->directory . '/' . $name);
                if ($sql === false) {
                    throw new RuntimeException("Migration {$name} can't be read");
                }
                try {
                    $this->db->script($sql);
                } catch (RuntimeException $e) {
                    $this->rollbackOpenTransaction();
                    throw new RuntimeException("Migration {$name} failed: " . $e->getMessage(), 0, $e);
                }
                if ($this->db->pdo()->inTransaction()) {
                    $this->rollbackOpenTransaction();
                    throw new RuntimeException("Migration {$name} failed: script left a transaction open");
                }
                $this->db->query('INSERT INTO `' . self::TABLE . '` (`name`) VALUES (?)', [$name]);
                $applied[] = $name;
            }
            return $applied;
        } finally {
            $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * Roll back an uncommitted SQL transaction started via START TRANSACTION inside Database::script().
     * Uses raw SQL ROLLBACK because PDO::rollBack() checks PDO's internal beginTransaction() flag, which is not set
     * by raw SQL statements even when pdo_mysql reports SERVER_STATUS_IN_TRANS via inTransaction().
     */
    private function rollbackOpenTransaction(): void
    {
        try {
            if ($this->db->pdo()->inTransaction()) {
                $this->db->pdo()->exec('ROLLBACK');
            }
        } catch (\Throwable) {
            // Connection closed; the server rolls back uncommitted session transactions automatically.
        }
    }

    /** On the first run in a database. The table is in schema.sql too, with the migrations it contains. */
    private function createTable(): void
    {
        $this->db->query('CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
            `name` varchar(100) NOT NULL,
            `applied_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    }
}
