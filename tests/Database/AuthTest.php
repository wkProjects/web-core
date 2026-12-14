<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use WkProjects\WebCore\Auth;
use WkProjects\WebCore\Password;
use WkProjects\WebCore\Session;
use WkProjects\WebCore\Users;

final class AuthTest extends DatabaseTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-06-01 12:00:00 UTC');
        Clock::set($this->clock);

        $this->createAccountSchema('`last_news` int(11) NOT NULL DEFAULT 0, `style` tinyint(1) NOT NULL DEFAULT 0');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    private function newSession(): Session
    {
        $storage = new MockArraySessionStorage();
        return new Session(static fn (): MockArraySessionStorage => $storage, cookieSent: false);
    }

    /** @param array<string, mixed> $values */
    private function resumedSession(array $values): Session
    {
        $storage = new MockArraySessionStorage();
        $storage->setSessionData(['_sf2_attributes' => $values]);
        return new Session(static fn (): MockArraySessionStorage => $storage, cookieSent: true);
    }

    /**
     * Verifies at PHPStan level 8 that currentUser() without $extraColumns directly satisfies wkqb's return type.
     *
     * @return array{id: int, nick: string}|null
     */
    private static function asWkqbUser(Auth $auth, Session $session): ?array
    {
        return $auth->currentUser($session);
    }

    /**
     * Verifies at PHPStan level 8 that currentUser() with $extraColumns guarantees id/nick while allowing explicit
     * boundary typing of extra fields in wkstats.
     *
     * @return array{id: int, nick: string, style: int}|null
     */
    private static function asWkstatsUser(Auth $auth, Session $session): ?array
    {
        $row = $auth->currentUser($session, extraColumns: ['style']);
        if ($row === null) {
            return null;
        }
        return [
            'id' => $row['id'],
            'nick' => $row['nick'],
            'style' => is_numeric($row['style'] ?? null) ? (int) $row['style'] : 0,
        ];
    }

    /**
     * Run a second connection in a child process that executes $updateSql inside a transaction, signals once it holds
     * the row lock, waits briefly while the parent enters Auth::attempt()/confirm() (taking an MVCC snapshot before
     * blocking on countAttempt()'s FOR UPDATE), and then commits.
     *
     * @template T
     * @param list<scalar|null> $params
     * @param callable(): T $duringLock
     * @return T
     */
    private function withConcurrentCommittedUpdate(string $updateSql, array $params, callable $duringLock): mixed
    {
        $payload = base64_encode((string) json_encode([
            'host' => (string) getenv('TEST_DB_HOST'),
            'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
            'name' => getenv('TEST_DB_NAME') ?: 'webcore_test',
            'user' => getenv('TEST_DB_USER') ?: 'root',
            'pass' => getenv('TEST_DB_PASS') ?: 'root',
            'sql' => $updateSql,
            'params' => $params,
        ]));
        $worker = <<<'PHP'
            $cfg = json_decode(base64_decode($argv[1]), true);
            $pdo = new PDO(
                "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset=utf8mb4",
                $cfg['user'],
                $cfg['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );
            $pdo->beginTransaction();
            $stmt = $pdo->prepare($cfg['sql']);
            $stmt->execute($cfg['params']);
            fwrite(STDOUT, "LOCKED\n");
            fflush(STDOUT);
            usleep(250000);
            $pdo->commit();
            PHP;

        $proc = proc_open(
            [PHP_BINARY, '-r', $worker, $payload],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn concurrent DB worker');
        }
        fclose($pipes[0]);
        try {
            $signal = fgets($pipes[1]);
            $stderr = '';
            if ($signal !== "LOCKED\n") {
                $stderr = (string) stream_get_contents($pipes[2]);
                throw new RuntimeException("Concurrent worker did not signal lock: {$stderr}");
            }
            return $duringLock();
        } finally {
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            if ($exit !== 0) {
                throw new RuntimeException("Concurrent worker exited with {$exit}: {$stderr}");
            }
        }
    }

    public function testLoginTrimsNickRehashesStoresVersionSessionColumnsAndLastLogin(): void
    {
        $legacyHash = password_hash('geheim123', PASSWORD_BCRYPT);
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `password_version`, `mail`, `last_news`, `login_failures`) VALUES (?, ?, ?, ?, ?, ?)',
            ['alice', $legacyHash, 3, 'alice@example.org', 42, 2],
        );

        $auth = new Auth($this->db, sessionColumns: ['last_news']);
        $session = $this->newSession();

        self::assertNull($auth->attempt('  alice  ', 'geheim123', $session));
        self::assertSame(1, $session->userId());
        self::assertSame(3, $session->passwordVersion());
        self::assertSame(42, $session->value('last_news'));

        $row = $this->db->one('SELECT * FROM `users` WHERE `id` = 1');
        self::assertNotNull($row);
        self::assertSame(0, $row['login_failures']);
        self::assertNull($row['login_locked_until']);
        self::assertNotNull($row['last_login']);
        self::assertFalse(Password::needsRehash((string) $row['password']), 'legacy bcrypt hash upgraded to Argon2id');
    }

    #[TestWith([true], 'login')]
    #[TestWith([false], 'confirmation')]
    public function testConcurrentRehashPreservesTheWinningHashAndAcceptsThePassword(bool $login): void
    {
        $password = 'geheim123';
        $legacyHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $upgradedHash = Password::hash($password);
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `password_version`, `mail`, `login_failures`) VALUES (?, ?, 3, ?, ?)',
            ['alice', $legacyHash, 'alice@example.org', Auth::MAX_FAILURES - 1],
        );

        $auth = new Auth($this->db);
        $session = $this->newSession();
        $this->withConcurrentCommittedUpdate(
            'UPDATE `users` SET `password` = ? WHERE `id` = ?',
            [$upgradedHash, 1],
            static function () use ($auth, $session, $password, $login): void {
                if ($login) {
                    self::assertNull($auth->attempt('alice', $password, $session));
                    self::assertSame(1, $session->userId());
                    self::assertSame(3, $session->passwordVersion());
                } else {
                    self::assertTrue($auth->confirm(1, $password));
                }
            },
        );

        $row = $this->db->one('SELECT * FROM `users` WHERE `id` = 1');
        self::assertNotNull($row);
        self::assertSame($upgradedHash, $row['password']);
        self::assertSame(3, $row['password_version']);
        self::assertSame(0, $row['login_failures']);
        self::assertNull($row['login_locked_until']);
        self::assertSame($login, $row['last_login'] !== null);
    }

    public function testNonzeroBanRevealsBanOnlyWithRightPassword(): void
    {
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `mail`, `banned`) VALUES (?, ?, ?, ?)',
            ['mallory', Password::hash('geheim123'), '', 2],
        );

        $auth = new Auth($this->db);
        $session = $this->newSession();

        self::assertSame(Auth::ERROR, $auth->attempt('mallory', 'wrong', $session));
        self::assertSame(Auth::BANNED, $auth->attempt('mallory', 'geheim123', $session));
        self::assertNull($session->userId());
        self::assertSame(0, $this->db->value('SELECT `login_failures` FROM `users` WHERE `id` = 1'));
    }

    public function testConcurrentBanOrPasswordResetPreventsStaleLoginAndConfirm(): void
    {
        $oldHash = Password::hash('oldpass123');
        $newHash = Password::hash('newpass123');
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `password_version`, `mail`) VALUES (?, ?, 0, ?)',
            ['alice', $oldHash, 'alice@example.org'],
        );

        $auth = new Auth($this->db);

        // 1. Concurrent ban (banned = 2) uncommitted when attempt() starts: must return BANNED without updating last_login
        $banSession = $this->newSession();
        $banResult = $this->withConcurrentCommittedUpdate(
            'UPDATE `users` SET `banned` = 2 WHERE `id` = ?',
            [1],
            static fn (): ?string => $auth->attempt('alice', 'oldpass123', $banSession),
        );
        self::assertSame(Auth::BANNED, $banResult);
        self::assertNull($banSession->userId());
        self::assertNull($this->db->value('SELECT `last_login` FROM `users` WHERE `id` = 1'));
        self::assertSame(0, $this->db->value('SELECT `login_failures` FROM `users` WHERE `id` = 1'));

        // Unban for password-reset race checks
        $this->db->query('UPDATE `users` SET `banned` = 0 WHERE `id` = 1');

        // 2. Concurrent password reset uncommitted when attempt() starts with old password: must fail without updating last_login
        $resetLoginSession = $this->newSession();
        $resetLoginResult = $this->withConcurrentCommittedUpdate(
            'UPDATE `users` SET `password` = ?, `password_version` = `password_version` + 1 WHERE `id` = ?',
            [$newHash, 1],
            static fn (): ?string => $auth->attempt('alice', 'oldpass123', $resetLoginSession),
        );
        self::assertSame(Auth::ERROR, $resetLoginResult);
        self::assertNull($resetLoginSession->userId());
        self::assertNull($this->db->value('SELECT `last_login` FROM `users` WHERE `id` = 1'));

        // 3. Concurrent password reset uncommitted when confirm() starts with previous password: must return false
        $thirdHash = Password::hash('thirdpass123');
        $confirmResult = $this->withConcurrentCommittedUpdate(
            'UPDATE `users` SET `password` = ?, `password_version` = `password_version` + 1 WHERE `id` = ?',
            [$thirdHash, 1],
            static fn (): bool => $auth->confirm(1, 'newpass123'),
        );
        self::assertFalse($confirmResult);
    }

    public function testCurrentUserValidatesExistenceNonzeroBansAndPasswordVersion(): void
    {
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `password_version`, `mail`, `style`) VALUES (?, ?, ?, ?, ?)',
            ['alice', Password::hash('geheim123'), 0, 'alice@example.org', 3],
        );

        $auth = new Auth($this->db);
        self::assertNull(self::asWkqbUser($auth, $this->newSession()));

        $valid = $this->resumedSession(['user_id' => 1, 'password_version' => 0]);
        self::assertSame(['id' => 1, 'nick' => 'alice'], self::asWkqbUser($auth, $valid));
        self::assertSame(['id' => 1, 'nick' => 'alice', 'style' => 3], self::asWkstatsUser($auth, $valid));

        // Session missing password_version must not match version 0
        $unversioned = $this->resumedSession(['user_id' => 1]);
        self::assertNull($auth->currentUser($unversioned));
        self::assertNull($unversioned->userId(), 'logged out on missing password_version');

        // Nonzero ban (including 2) logs out active session
        $this->db->query('UPDATE `users` SET `banned` = 2 WHERE `id` = 1');
        $bannedSession = $this->resumedSession(['user_id' => 1, 'password_version' => 0]);
        self::assertNull($auth->currentUser($bannedSession));
        self::assertNull($bannedSession->userId());
        $this->db->query('UPDATE `users` SET `banned` = 0 WHERE `id` = 1');

        // Deleted user logs out active session
        $deletedSession = $this->resumedSession(['user_id' => 999, 'password_version' => 0]);
        self::assertNull($auth->currentUser($deletedSession));
        self::assertNull($deletedSession->userId());
    }

    public function testRefreshPasswordVersionKeepsOtherTabsInSameBrowserAndRevokesOtherSessions(): void
    {
        $users = new Users($this->db);
        $userId = $users->create('alice', 'geheim123', 'alice@example.org');
        $this->db->query('UPDATE `users` SET `last_news` = 9 WHERE `id` = ?', [$userId]);

        $auth = new Auth($this->db, sessionColumns: ['last_news']);
        $browserA = $this->newSession();
        $browserB = $this->newSession();

        self::assertNull($auth->attempt('alice', 'geheim123', $browserA));
        self::assertNull($auth->attempt('alice', 'geheim123', $browserB));

        // Tab 1 in Browser A rendered a form with csrfToken before Tab 2 changed the password
        $tab1Csrf = $browserA->csrfToken();
        $version = $browserA->passwordVersion();

        $this->db->transaction(static function () use ($users, $userId, $version): void {
            $users->changePassword($userId, 'neuespasswort123', $version);
        });
        $browserA->refreshPasswordVersion($version + 1);

        // Browser A stays authenticated, keeps snapshot values, and Tab 1's CSRF token still validates
        self::assertSame(['id' => $userId, 'nick' => 'alice'], $auth->currentUser($browserA));
        self::assertSame(9, $browserA->value('last_news'));
        self::assertTrue($browserA->isValidCsrfToken($tab1Csrf));

        // Browser B still holds the old password version and is revoked on its next request
        self::assertNull($auth->currentUser($browserB));
        self::assertNull($browserB->userId());
    }

    public function testLockoutExpiryAndOverlongPasswordCap(): void
    {
        $this->db->query(
            'INSERT INTO `users` (`nick`, `password`, `mail`) VALUES (?, ?, ?)',
            ['bob', Password::hash('geheim123'), ''],
        );

        $auth = new Auth($this->db);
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
            'INSERT INTO `users` (`nick`, `password`, `mail`) VALUES (?, ?, ?)',
            ['carol', Password::hash('geheim123'), ''],
        );

        $auth = new Auth($this->db);

        self::assertFalse($auth->confirm(1, 'wrong1'));
        self::assertTrue($auth->confirm(1, 'geheim123'));
        self::assertSame(0, $this->db->value('SELECT `login_failures` FROM `users` WHERE `id` = 1'));

        for ($i = 0; $i < Auth::MAX_FAILURES; $i++) {
            self::assertFalse($auth->confirm(1, 'wrong'));
        }
        // Locked for both confirm() and attempt()
        self::assertFalse($auth->confirm(1, 'geheim123'));
        self::assertSame(Auth::ERROR, $auth->attempt('carol', 'geheim123', $this->newSession()));
    }
}
