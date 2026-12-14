<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WkProjects\WebCore\Database;

abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    /** @var array{host: string, port: int, name: string, user: string, pass: string, sslCaFile: null} */
    private array $settings;

    protected function setUp(): void
    {
        $host = getenv('TEST_DB_HOST');
        if ($host === false || $host === '') {
            self::markTestSkipped('TEST_DB_HOST is not set');
        }
        $port = (int) (getenv('TEST_DB_PORT') ?: 3306);
        $user = getenv('TEST_DB_USER') ?: 'root';
        $pass = getenv('TEST_DB_PASS') ?: 'root';
        $name = getenv('TEST_DB_NAME') ?: 'webcore_test';
        if (!str_ends_with($name, '_test')) {
            throw new RuntimeException("TEST_DB_NAME must end with _test, got '{$name}'");
        }

        $admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $admin->exec("DROP DATABASE IF EXISTS `{$name}`");
        $admin->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");

        $this->settings = [
            'host' => $host,
            'port' => $port,
            'name' => $name,
            'user' => $user,
            'pass' => $pass,
            'sslCaFile' => null,
        ];
        $this->db = new Database($this->settings);
    }

    protected function secondConnection(): Database
    {
        return new Database($this->settings);
    }

    protected function createAccountSchema(string $extraUserColumns = ''): void
    {
        $extra = $extraUserColumns !== '' ? "\n  {$extraUserColumns}," : '';
        $this->db->script("CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nick` varchar(20) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_version` int(10) unsigned NOT NULL DEFAULT 0,
  `mail` varchar(100) NOT NULL,
  `mail_key` varchar(100) GENERATED ALWAYS AS (nullif(`mail`,'')) VIRTUAL COMMENT 'mail, NULL without address: unique, but any number of accounts may have none',
  `banned` tinyint(1) NOT NULL DEFAULT 0,
  `registered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_login` timestamp NULL DEFAULT NULL,
  `reset_hash` char(64) DEFAULT NULL,
  `reset_expires` int(11) DEFAULT NULL,
  `login_failures` int(11) NOT NULL DEFAULT 0,
  `login_locked_until` int(11) DEFAULT NULL,{$extra}
  PRIMARY KEY (`id`),
  UNIQUE KEY `nick` (`nick`),
  UNIQUE KEY `mail` (`mail_key`),
  KEY `idx_reset_hash` (`reset_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
CREATE TABLE `reset_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `login` varchar(100) NOT NULL,
  `requested_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");
    }
}
