<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use function Symfony\Component\Clock\now;

/**
 * Database operations for the two-step password reset flow against `users` and `reset_requests`:
 *  1. Queue a reset request without revealing whether the account exists.
 *  2. Verify a 64-hex-char reset token (only its SHA-256 hash is stored) and atomically replace the password,
 *     incrementing `password_version` to revoke existing sessions.
 */
final readonly class PasswordReset
{
    public const string TABLE = 'reset_requests';

    public function __construct(private Database $db)
    {
    }

    /** Queue a reset request. Always performs one INSERT so there is no timing difference between known and unknown accounts. */
    public function queueRequest(string $login): void
    {
        $this->db->query(
            'INSERT INTO `' . self::TABLE . '` (`login`, `requested_at`) VALUES (?, ?)',
            [mb_substr($login, 0, 100), now()->getTimestamp()],
        );
    }

    /** @return array{id: int, nick: string}|null account for a valid, unexpired token */
    public function accountForToken(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return null;
        }
        $row = $this->db->one(
            'SELECT `id`, `nick` FROM `' . Auth::TABLE . '` WHERE `reset_hash` = ? AND `reset_expires` >= ? LIMIT 1',
            [hash('sha256', $token), now()->getTimestamp()],
        );
        return $row === null ? null : ['id' => (int) $row['id'], 'nick' => (string) $row['nick']];
    }

    /**
     * Atomically consume the reset token, update the password hash, increment password_version and clear any
     * active login lockout. Returns false if the token was already used or expired in the meantime.
     */
    public function resetPassword(string $token, int $userId, string $newPassword): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return false;
        }
        $updated = $this->db->query(
            'UPDATE `' . Auth::TABLE . '` SET `password` = ?, `password_version` = `password_version` + 1, `reset_hash` = NULL, `reset_expires` = NULL, `login_failures` = 0, `login_locked_until` = NULL WHERE `id` = ? AND `reset_hash` = ? AND `reset_expires` >= ?',
            [Password::hash($newPassword), $userId, hash('sha256', $token), now()->getTimestamp()],
        );
        return $updated->rowCount() === 1;
    }
}
