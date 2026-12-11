<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use InvalidArgumentException;

use function Symfony\Component\Clock\now;

/**
 * Database operations for the two-step password reset flow:
 *  1. Queue a reset request without revealing whether the account exists.
 *  2. Verify a 64-hex-char reset token (only its SHA-256 hash is stored) and atomically replace the password.
 */
final readonly class PasswordReset
{
    public function __construct(
        private Database $db,
        private string $usersTable,
        private string $requestsTable,
    ) {
        self::assertIdentifier($usersTable);
        self::assertIdentifier($requestsTable);
    }

    /** Queue a reset request. Always performs one INSERT so there is no timing difference between known and unknown accounts. */
    public function queueRequest(string $login): void
    {
        $this->db->query(
            "INSERT INTO `{$this->requestsTable}` (`r_login`, `r_time`) VALUES (?, ?)",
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
            "SELECT `u_id`, `u_nick` FROM `{$this->usersTable}` WHERE `u_reset_hash` = ? AND `u_reset_expires` >= ? LIMIT 1",
            [hash('sha256', $token), now()->getTimestamp()],
        );
        return $row === null ? null : ['id' => (int) $row['u_id'], 'nick' => (string) $row['u_nick']];
    }

    /**
     * Atomically consume the reset token, update the password hash and clear any active login lockout.
     * Returns false if the token was already used or expired in the meantime.
     */
    public function resetPassword(string $token, int $userId, string $newPassword): bool
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return false;
        }
        $updated = $this->db->query(
            "UPDATE `{$this->usersTable}` SET `u_pass` = ?, `u_reset_hash` = NULL, `u_reset_expires` = NULL, `u_login_failures` = 0, `u_login_locked_until` = NULL WHERE `u_id` = ? AND `u_reset_hash` = ? AND `u_reset_expires` >= ?",
            [Password::hash($newPassword), $userId, hash('sha256', $token), now()->getTimestamp()],
        );
        return $updated->rowCount() === 1;
    }

    private static function assertIdentifier(string $identifier): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier: {$identifier}");
        }
    }
}
