<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use LogicException;
use WkProjects\WebCore\DuplicateKeyException;
use WkProjects\WebCore\PasswordReset;
use WkProjects\WebCore\StaleAccountException;
use WkProjects\WebCore\Users;

final class UsersTest extends DatabaseTestCase
{
    private Users $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createAccountSchema();
        $this->db->script('CREATE TABLE `audit_notes` (
            `id` int AUTO_INCREMENT PRIMARY KEY,
            `note` varchar(50) NOT NULL,
            UNIQUE KEY `unique_note` (`note`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');
        $this->users = new Users($this->db);
    }

    public function testCreateLookupsMultipleEmptyMailsAndDelete(): void
    {
        $aliceId = $this->users->create('  Alice  ', 'geheim123', 'alice@example.org');
        $noMailA = $this->users->create('NoMailA', 'geheim123', '');
        $noMailB = $this->users->create('NoMailB', 'geheim123', '');

        self::assertSame(1, $aliceId);
        self::assertSame(2, $noMailA);
        self::assertSame(3, $noMailB);

        $alice = $this->db->one('SELECT * FROM `users` WHERE `id` = ?', [$aliceId]);
        self::assertNotNull($alice);
        self::assertSame('Alice', $alice['nick']);
        self::assertSame(0, $alice['password_version']);
        self::assertNotNull($alice['last_login']);
        self::assertTrue(password_verify('geheim123', (string) $alice['password']));

        self::assertTrue($this->users->nickExists('  alice '));
        self::assertFalse($this->users->nickExists('alice', excludeUserId: $aliceId));
        self::assertFalse($this->users->nickExists('   '));

        self::assertFalse($this->users->mailInUse(''));
        self::assertTrue($this->users->mailInUse('ALICE@example.org'));
        self::assertFalse($this->users->mailInUse('ALICE@example.org', excludeUserId: $aliceId));

        $this->users->delete($noMailB);
        self::assertFalse($this->users->nickExists('NoMailB'));
    }

    public function testUpdateAccountRequiresActiveTransaction(): void
    {
        $id = $this->users->create('alice', 'geheim123', 'alice@example.org');

        $this->expectException(LogicException::class);
        $this->users->updateAccount($id, 'alice@example.org', 'alice@example.org', 0);
    }

    public function testUpdateAccountPreservesResetTokenOnNickOnlyEditAndClearsOnCaseChange(): void
    {
        $id = $this->users->create('alice', 'geheim123', 'alice@example.org');
        $hash = str_repeat('a', 64);
        $this->db->query('UPDATE `users` SET `reset_hash` = ?, `reset_expires` = 1800000000 WHERE `id` = ?', [$hash, $id]);

        // Rename without changing email: reset token stays intact
        $this->db->transaction(function () use ($id): void {
            $this->users->updateAccount($id, 'alice@example.org', 'alice@example.org', 0, '  AliceRenamed  ');
        });

        $afterNickEdit = $this->db->one('SELECT `nick`, `mail`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?', [$id]);
        self::assertSame([
            'nick' => 'AliceRenamed',
            'mail' => 'alice@example.org',
            'reset_hash' => $hash,
            'reset_expires' => 1800000000,
        ], $afterNickEdit);

        // Case-only email change: clears reset token
        $this->db->transaction(function () use ($id): void {
            $this->users->updateAccount($id, 'Alice@Example.org', 'alice@example.org', 0);
        });

        $afterMailCaseEdit = $this->db->one('SELECT `nick`, `mail`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?', [$id]);
        self::assertSame([
            'nick' => 'AliceRenamed',
            'mail' => 'Alice@Example.org',
            'reset_hash' => null,
            'reset_expires' => null,
        ], $afterMailCaseEdit);
    }

    public function testStaleAccountExceptionRollsBackEarlierWritesInTransaction(): void
    {
        $id = $this->users->create('alice', 'geheim123', 'alice@example.org');

        // 1. Bytewise expectedMail mismatch (e.g. concurrent email change in another tab) rolls back earlier write
        try {
            $this->db->transaction(function () use ($id): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-stale-mail']);
                $this->users->updateAccount($id, 'new@example.org', 'Alice@example.org', 0);
            });
            self::fail('Expected StaleAccountException for bytewise expectedMail mismatch');
        } catch (StaleAccountException) {
        }
        self::assertFalse($this->db->exists('SELECT 1 FROM `audit_notes` WHERE `note` = ?', ['before-stale-mail']));

        // 2. Stale password version on changePassword() after updateAccount() rolls back both updateAccount() and domain writes
        try {
            $this->db->transaction(function () use ($id): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-stale-pass']);
                $this->users->updateAccount($id, 'changed@example.org', 'alice@example.org', 0, 'ChangedNick');
                $this->users->changePassword($id, 'newpass123', 99);
            });
            self::fail('Expected StaleAccountException for mismatched password version');
        } catch (StaleAccountException) {
        }
        self::assertFalse($this->db->exists('SELECT 1 FROM `audit_notes` WHERE `note` = ?', ['before-stale-pass']));
        $row = $this->db->one('SELECT `nick`, `mail`, `password_version` FROM `users` WHERE `id` = ?', [$id]);
        self::assertSame(['nick' => 'alice', 'mail' => 'alice@example.org', 'password_version' => 0], $row);

        // 3. Password reset committing on another connection before updateAccount() locks rejects the stale form and rolls back
        $token = bin2hex(random_bytes(32));
        $this->db->query(
            'UPDATE `users` SET `reset_hash` = ?, `reset_expires` = ? WHERE `id` = ?',
            [hash('sha256', $token), time() + 3600, $id],
        );
        // Simulate controller reading expectedMail and session version = 0 before the reset commits on another connection
        $expectedMail = 'alice@example.org';
        $expectedVersion = 0;
        self::assertTrue((new PasswordReset($this->secondConnection()))->resetPassword($token, $id, 'resetwinner123'));
        $afterReset = $this->db->one(
            'SELECT `nick`, `mail`, `password`, `password_version`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?',
            [$id],
        );

        try {
            $this->db->transaction(function () use ($id, $expectedMail, $expectedVersion): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-reset-race']);
                $this->users->updateAccount($id, 'stale@example.org', $expectedMail, $expectedVersion, 'StaleNick');
                $this->users->changePassword($id, 'stalepass123', $expectedVersion);
            });
            self::fail('Expected StaleAccountException after concurrent password reset committed');
        } catch (StaleAccountException) {
        }
        self::assertFalse($this->db->exists('SELECT 1 FROM `audit_notes` WHERE `note` = ?', ['before-reset-race']));
        self::assertSame(
            $afterReset,
            $this->db->one('SELECT `nick`, `mail`, `password`, `password_version`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?', [$id]),
        );

        // 4. Nonzero ban (banned = 2) throws StaleAccountException on both updateAccount() and changePassword()
        $this->db->query('UPDATE `users` SET `banned` = 2 WHERE `id` = ?', [$id]);
        try {
            $this->db->transaction(function () use ($id): void {
                $this->users->updateAccount($id, 'alice@example.org', 'alice@example.org', 1);
            });
            self::fail('Expected StaleAccountException for banned user in updateAccount()');
        } catch (StaleAccountException) {
        }
        try {
            $this->db->transaction(function () use ($id): void {
                $this->users->changePassword($id, 'newpass123', 1);
            });
            self::fail('Expected StaleAccountException for banned user in changePassword()');
        } catch (StaleAccountException) {
        }
    }

    public function testDuplicateKeyRollsBackAccountPasswordResetFieldsAndApplicationWrites(): void
    {
        $aliceId = $this->users->create('alice', 'geheim123', 'alice@example.org');
        $bobId = $this->users->create('bob', 'geheim123', 'bob@example.org');
        $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['taken-domain-key']);

        $tokenHash = str_repeat('f', 64);
        $this->db->query(
            'UPDATE `users` SET `reset_hash` = ?, `reset_expires` = 1850000000 WHERE `id` = ?',
            [$tokenHash, $bobId],
        );
        $bobBefore = $this->db->one(
            'SELECT `nick`, `mail`, `password`, `password_version`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?',
            [$bobId],
        );

        // Duplicate key on mail inside updateAccount()
        try {
            $this->db->transaction(function () use ($bobId): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-dup-mail']);
                $this->users->updateAccount($bobId, 'ALICE@example.org', 'bob@example.org', 0);
            });
            self::fail('Expected DuplicateKeyException on mail');
        } catch (DuplicateKeyException $e) {
            self::assertSame(Users::KEY_MAIL, $e->key);
        }

        // Duplicate key on nick inside updateAccount()
        try {
            $this->db->transaction(function () use ($bobId): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-dup-nick']);
                $this->users->updateAccount($bobId, 'bob@example.org', 'bob@example.org', 0, ' ALICE ');
            });
            self::fail('Expected DuplicateKeyException on nick');
        } catch (DuplicateKeyException $e) {
            self::assertSame(Users::KEY_NICK, $e->key);
        }

        // Duplicate key in a later domain write AFTER both updateAccount() and changePassword() succeeded:
        // nick, mail, password hash, password_version, both reset fields and earlier domain writes all roll back
        try {
            $this->db->transaction(function () use ($bobId): void {
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['before-later-dup']);
                $this->users->updateAccount($bobId, 'bob-new@example.org', 'bob@example.org', 0, 'BobNew');
                $this->users->changePassword($bobId, 'brandnewpass123', 0);
                $this->db->query('INSERT INTO `audit_notes` (`note`) VALUES (?)', ['taken-domain-key']);
            });
            self::fail('Expected DuplicateKeyException on later domain write');
        } catch (DuplicateKeyException $e) {
            self::assertSame('unique_note', $e->key);
        }

        self::assertSame(1, $aliceId);
        self::assertSame(1, $this->db->value('SELECT COUNT(*) FROM `audit_notes`'));
        self::assertSame(
            $bobBefore,
            $this->db->one('SELECT `nick`, `mail`, `password`, `password_version`, `reset_hash`, `reset_expires` FROM `users` WHERE `id` = ?', [$bobId]),
            'all user fields including password hash, password_version and reset fields rolled back',
        );
    }
}
