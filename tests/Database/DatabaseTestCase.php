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

        $this->db = new Database([
            'host' => $host,
            'port' => $port,
            'name' => $name,
            'user' => $user,
            'pass' => $pass,
            'sslCaFile' => null,
        ]);
    }
}
