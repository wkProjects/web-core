<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use WkProjects\WebCore\Auth;
use WkProjects\WebCore\Password;
use WkProjects\WebCore\Session;

final class AuthTest extends DatabaseTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-06-01 12:00:00 UTC');
        Clock::set($this->clock);

        $this->db->script('CREATE TABLE `accounts` (
            `u_id` int AUTO_INCREMENT PRIMARY KEY,
            `u_nick` varchar(50) NOT NULL UNIQUE,
            `u_pass` varchar(255) NOT NULL,
            `u_banned` tinyint(1) NOT NULL DEFAULT 0,
            `u_lastnews` int NOT NULL DEFAULT 0,
            `u_last_login` timestamp NULL DEFAULT NULL,
            `u_login_failures` tinyint unsigned NOT NULL DEFAULT 0,
            `u_login_locked_until` int unsigned NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
    }

    protected function tearDown(): void
    {
        Clock::set(new \Symfony\Component\Clock\NativeClock());
        parent::tearDown();
    }

    private function newSession(): Session
    {
        $storage = new MockArraySessionStorage();
        return new Session(static fn (): MockArraySessionStorage => $storage, cookieSent: false);
    }

    public function testLoginRehashSessionColumnsAndLastLogin(): void
    {
        $legacyHash = password_hash('geheim123', PASSWORD_BCRYPT);
        $this->db->query(
            'INSERT INTO `accounts` (`u_nick`, `u_pass`, `u_lastnews`, `u_login_failures`) VALUES (?, ?, ?, ?)',
            ['alice', $legacyHash, 42, 2],
        );

        $auth = new Auth($this->db, table: 'accounts', bannedColumn: 'u_banned', lastLoginColumn: 'u_last_login', sessionColumns: ['u_lastnews']);
        $session = $this->newSession();

        self::assertNull($auth->attempt('alice', 'geheim123', $session));
        self::assertSame(1, $session->userId());
        self::assertSame(42, $session->value('u_lastnews'));

        $row = $this->db->one('SELECT * FROM `accounts` WHERE `u_id` = 1');
        self::assertNotNull($row);
        self::assertSame(0, $row['u_login_failures']);
        self::assertNull($row['u_login_locked_until']);
        self::assertNotNull($row['u_last_login']);
        self::assertFalse(Password::needsRehash((string) $row['u_pass']), 'legacy bcrypt hash upgraded to Argon2id');
    }

    public function testBannedAccountRevealsBanOnlyWithRightPassword(): void
    {
        $this->db->query(
            'INSERT INTO `accounts` (`u_nick`, `u_pass`, `u_banned`) VALUES (?, ?, 1)',
            ['mallory', Password::hash('geheim123')],
        );

        $auth = new Auth($this->db, table: 'accounts', bannedColumn: 'u_banned');
        $session = $this->newSession();

        self::assertSame(Auth::ERROR, $auth->attempt('mallory', 'wrong', $session));
        self::assertSame(Auth::BANNED, $auth->attempt('mallory', 'geheim123', $session));
        self::assertNull($session->userId());
        self::assertSame(0, $this->db->value('SELECT `u_login_failures` FROM `accounts` WHERE `u_id` = 1'));
    }

    public function testLockoutExpiryAndOverlongPasswordCap(): void
    {
        $this->db->query(
            'INSERT INTO `accounts` (`u_nick`, `u_pass`) VALUES (?, ?)',
            ['bob', Password::hash('geheim123')],
        );

        $auth = new Auth($this->db, table: 'accounts');
        $session = $this->newSession();

        // Unknown user returns generic error
        self::assertSame(Auth::ERROR, $auth->attempt('nobody', 'geheim123', $session));

        // Overlong password counts as a failure
        self::assertSame(Auth::ERROR, $auth->attempt('bob', str_repeat('x', Password::MAX_LENGTH + 1), $session));
        for ($i = 1; $i < Auth::MAX_FAILURES; $i++) {
            self::assertSame(Auth::ERROR, $auth->attempt('bob', 'wrong', $session));
        }

        // Account is now locked: even the right password fails
        self::assertSame(Auth::ERROR, $auth->attempt('bob', 'geheim123', $session));
        self::assertNull($session->userId());

        // Advance clock past lockout window: login succeeds again
        $this->clock->sleep(Auth::LOCK_SECONDS + 1);
        self::assertNull($auth->attempt('bob', 'geheim123', $session));
        self::assertSame(1, $session->userId());
    }

    public function testConfirmSharesAtomicLockoutWithLogin(): void
    {
        $this->db->query(
            'INSERT INTO `accounts` (`u_nick`, `u_pass`) VALUES (?, ?)',
            ['carol', Password::hash('geheim123')],
        );

        $auth = new Auth($this->db, table: 'accounts');

        self::assertFalse($auth->confirm(1, 'wrong1'));
        self::assertTrue($auth->confirm(1, 'geheim123'));
        self::assertSame(0, $this->db->value('SELECT `u_login_failures` FROM `accounts` WHERE `u_id` = 1'));

        for ($i = 0; $i < Auth::MAX_FAILURES; $i++) {
            self::assertFalse($auth->confirm(1, 'wrong'));
        }
        // Locked for both confirm() and attempt()
        self::assertFalse($auth->confirm(1, 'geheim123'));
        self::assertSame(Auth::ERROR, $auth->attempt('carol', 'geheim123', $this->newSession()));
    }
}
