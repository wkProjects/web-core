<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use LogicException;

/**
 * Shared lookups, nickname normalization and transactional mutations on the unified `users` table.
 *
 * Mutation methods do not open their own transactions (Database::transaction() does not nest): run them inside
 * the application's transaction together with any domain writes, and catch StaleAccountException and
 * DuplicateKeyException outside transaction() so partial writes roll back.
 */
final readonly class Users
{
    public const int MAX_NICK = 20;
    public const string KEY_NICK = 'nick';
    public const string KEY_MAIL = 'mail';

    public function __construct(private Database $db)
    {
    }

    public static function normalizeNick(string $nick): string
    {
        return trim($nick);
    }

    /** @return 'empty'|'too_long'|null */
    public static function nickProblem(string $nick): ?string
    {
        $normalized = self::normalizeNick($nick);
        if ($normalized === '') {
            return 'empty';
        }
        if (mb_strlen($normalized) > self::MAX_NICK) {
            return 'too_long';
        }
        return null;
    }

    public function nickExists(string $nick, ?int $excludeUserId = null): bool
    {
        $normalized = self::normalizeNick($nick);
        if ($normalized === '') {
            return false;
        }
        if ($excludeUserId !== null) {
            return $this->db->exists(
                'SELECT 1 FROM `' . Auth::TABLE . '` WHERE `nick` = ? AND `id` <> ? LIMIT 1',
                [$normalized, $excludeUserId],
            );
        }
        return $this->db->exists('SELECT 1 FROM `' . Auth::TABLE . '` WHERE `nick` = ? LIMIT 1', [$normalized]);
    }

    public function mailInUse(string $mail, ?int $excludeUserId = null): bool
    {
        if ($mail === '') {
            return false;
        }
        if ($excludeUserId !== null) {
            return $this->db->exists(
                'SELECT 1 FROM `' . Auth::TABLE . '` WHERE `mail_key` = ? AND `id` <> ? LIMIT 1',
                [$mail, $excludeUserId],
            );
        }
        return $this->db->exists('SELECT 1 FROM `' . Auth::TABLE . '` WHERE `mail_key` = ? LIMIT 1', [$mail]);
    }

    public function create(string $nick, string $password, string $mail): int
    {
        $this->db->query(
            'INSERT INTO `' . Auth::TABLE . '` (`nick`, `password`, `mail`, `last_login`) VALUES (?, ?, ?, CURRENT_TIMESTAMP)',
            [self::normalizeNick($nick), Password::hash($password), $mail],
        );
        return $this->db->insertId();
    }

    /**
     * Lock the account row inside an active transaction, verify its expected state, and update the e-mail address
     * and optional normalized nickname. Clears any outstanding password reset token whenever the stored e-mail
     * address changes (including case-only changes).
     *
     * @throws LogicException if called outside an active database transaction
     * @throws StaleAccountException if the account is missing, banned, has a newer password version, or its e-mail changed concurrently
     */
    public function updateAccount(int $userId, string $mail, string $expectedMail, int $expectedVersion, ?string $nick = null): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new LogicException('Users::updateAccount() must be called inside an active transaction');
        }
        $row = $this->db->one(
            'SELECT `nick`, `mail`, `password_version`, `banned` FROM `' . Auth::TABLE . '` WHERE `id` = ? FOR UPDATE',
            [$userId],
        );
        if (
            $row === null
            || (int) $row['banned'] !== 0
            || (int) $row['password_version'] !== $expectedVersion
            || (string) $row['mail'] !== $expectedMail
        ) {
            throw new StaleAccountException('Account state changed concurrently');
        }

        $lockedNick = (string) $row['nick'];
        $lockedMail = (string) $row['mail'];
        $newNick = $nick !== null ? self::normalizeNick($nick) : $lockedNick;
        if ($mail !== $lockedMail) {
            $this->db->query(
                'UPDATE `' . Auth::TABLE . '` SET `nick` = ?, `mail` = ?, `reset_hash` = NULL, `reset_expires` = NULL WHERE `id` = ?',
                [$newNick, $mail, $userId],
            );
        } elseif ($newNick !== $lockedNick) {
            $this->db->query(
                'UPDATE `' . Auth::TABLE . '` SET `nick` = ? WHERE `id` = ?',
                [$newNick, $userId],
            );
        }
    }

    /**
     * Replace the password hash, increment password_version and clear any active password reset token where the
     * account still matches $expectedVersion and is not banned.
     *
     * @throws StaleAccountException if the account is missing, banned, or its password version changed concurrently
     */
    public function changePassword(int $userId, string $newPassword, int $expectedVersion): void
    {
        $updated = $this->db->query(
            'UPDATE `' . Auth::TABLE . '` SET `password` = ?, `password_version` = `password_version` + 1, `reset_hash` = NULL, `reset_expires` = NULL WHERE `id` = ? AND `password_version` = ? AND `banned` = 0',
            [Password::hash($newPassword), $userId, $expectedVersion],
        );
        if ($updated->rowCount() !== 1) {
            throw new StaleAccountException('Account password version changed concurrently');
        }
    }

    public function delete(int $userId): void
    {
        $this->db->query('DELETE FROM `' . Auth::TABLE . '` WHERE `id` = ?', [$userId]);
    }
}
