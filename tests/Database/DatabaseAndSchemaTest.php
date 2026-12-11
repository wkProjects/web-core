<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use WkProjects\WebCore\Command\CleanupSessionsCommand;
use WkProjects\WebCore\Command\MigrateCommand;
use WkProjects\WebCore\CronLog;
use WkProjects\WebCore\DuplicateKeyException;
use WkProjects\WebCore\Migrations;
use WkProjects\WebCore\SchemaDump;
use WkProjects\WebCore\Session;

final class DatabaseAndSchemaTest extends DatabaseTestCase
{
    public function testQueriesTransactionsAndDuplicateKeyStripsPii(): void
    {
        $this->db->script('CREATE TABLE `items` (
            `id` int AUTO_INCREMENT PRIMARY KEY,
            `email` varchar(100) NOT NULL,
            UNIQUE KEY `unique_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');

        self::assertSame('+00:00', $this->db->value('SELECT @@session.time_zone'));

        $this->db->query('INSERT INTO `items` (`email`) VALUES (?)', ['secret-user@example.org']);
        $id = $this->db->insertId();
        self::assertSame(1, $id);
        self::assertTrue($this->db->exists('SELECT 1 FROM `items` WHERE `id` = ?', [$id]));
        self::assertSame(['id' => 1, 'email' => 'secret-user@example.org'], $this->db->one('SELECT * FROM `items` WHERE `id` = ?', [$id]));
        self::assertCount(1, $this->db->all('SELECT * FROM `items`'));

        try {
            $this->db->query('INSERT INTO `items` (`email`) VALUES (?)', ['secret-user@example.org']);
            self::fail('Expected DuplicateKeyException');
        } catch (DuplicateKeyException $e) {
            self::assertSame('unique_email', $e->key);
            self::assertStringNotContainsString('secret-user@example.org', $e->getMessage(), 'PII value must not appear in exception message');
        }

        // Rollback on exception inside transaction
        try {
            $this->db->transaction(function (): never {
                $this->db->query('INSERT INTO `items` (`email`) VALUES (?)', ['rolled-back@example.org']);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
            // expected
        }
        self::assertFalse($this->db->exists('SELECT 1 FROM `items` WHERE `email` = ?', ['rolled-back@example.org']));
    }

    public function testMigrationsMigrateCommandAndSchemaDump(): void
    {
        $dir = sys_get_temp_dir() . '/webcore-db-mig-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        try {
            file_put_contents($dir . '/0001-create-notes.sql', 'CREATE TABLE `notes` (`id` int AUTO_INCREMENT PRIMARY KEY, `body` varchar(50) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;');
            file_put_contents($dir . '/0002-add-title.sql', 'ALTER TABLE `notes` ADD COLUMN `title` varchar(50) NOT NULL DEFAULT "";');

            $migrations = new Migrations($this->db, $dir);
            $command = new MigrateCommand($migrations);

            $statusOutput = new BufferedOutput();
            self::assertSame(Command::SUCCESS, $command($statusOutput, status: true));
            self::assertStringContainsString('0001-create-notes.sql, 0002-add-title.sql', $statusOutput->fetch());

            $runOutput = new BufferedOutput();
            self::assertSame(Command::SUCCESS, $command($runOutput));
            self::assertStringContainsString('2 Migration(en) ausgeführt.', $runOutput->fetch());
            self::assertSame([], $migrations->pending());

            // Second run is a no-op
            $noopOutput = new BufferedOutput();
            self::assertSame(Command::SUCCESS, $command($noopOutput));
            self::assertStringContainsString('Datenbank ist aktuell.', $noopOutput->fetch());

            // SchemaDump strips AUTO_INCREMENT and includes schema_migrations rows
            $this->db->query('INSERT INTO `notes` (`body`, `title`) VALUES (?, ?)', ['hi', 't']);
            $dump = SchemaDump::sql($this->db);
            self::assertStringContainsString('CREATE TABLE `notes`', $dump);
            self::assertStringNotContainsString('AUTO_INCREMENT=2', $dump);
            self::assertStringContainsString("'0001-create-notes.sql'", $dump);
            self::assertStringContainsString("'0002-add-title.sql'", $dump);

            // Re-loading schema dump leaves no pending migrations
            $this->db->script($dump);
            self::assertSame([], $migrations->pending());
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function testCronLogAndSessionCleanup(): void
    {
        $this->db->script('CREATE TABLE `cron_logs` (
            `id` int AUTO_INCREMENT PRIMARY KEY,
            `timestamp` timestamp NOT NULL DEFAULT current_timestamp(),
            `command` varchar(50) NOT NULL,
            `message` text NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        CREATE TABLE `sessions` (
            `sess_id` varbinary(128) NOT NULL PRIMARY KEY,
            `sess_data` blob NOT NULL,
            `sess_lifetime` int unsigned NOT NULL,
            `sess_time` int unsigned NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;');

        $log = new CronLog($this->db, 'cron:test');
        $log->write('recent entry');
        $this->db->query(
            'INSERT INTO `cron_logs` (`timestamp`, `command`, `message`) VALUES (CURRENT_DATE() - INTERVAL ? DAY, ?, ?)',
            [CronLog::KEEP_DAYS + 5, 'cron:test', 'old entry'],
        );
        self::assertSame(1, $log->deleteOld());
        self::assertSame(1, $this->db->value('SELECT COUNT(*) FROM `cron_logs`'));

        $this->db->query('INSERT INTO `sessions` VALUES (?, ?, ?, ?)', ['expired', 'x', time() - 10, time() - 100]);
        $this->db->query('INSERT INTO `sessions` VALUES (?, ?, ?, ?)', ['active', 'x', time() + 600, time()]);

        $output = new BufferedOutput();
        self::assertSame(Command::SUCCESS, (new CleanupSessionsCommand($this->db))($output));
        self::assertStringContainsString('1 abgelaufene Sitzungen gelöscht', $output->fetch());
        self::assertSame(0, Session::deleteExpired($this->db));
        self::assertTrue($this->db->exists('SELECT 1 FROM `sessions` WHERE `sess_id` = ?', ['active']));
    }
}
