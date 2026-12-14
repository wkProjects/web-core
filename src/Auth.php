<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use InvalidArgumentException;

use function Symfony\Component\Clock\now;

/**
 * Logging in with nickname and password, starting and validating the login session, and confirming the current
 * password of a logged-in user against the unified `users` table. Failed attempts are counted atomically under a
 * row lock (FOR UPDATE) before password verification, so parallel requests cannot bypass the lockout, and account
 * state is re-verified under a short row lock after password verification so stale credentials or concurrent bans
 * cannot succeed.
 */
final readonly class Auth
{
    public const string TABLE = 'users';
    /** After this many wrong passwords the account is locked for LOCK_SECONDS. Per account, because behind the proxy there is no reliable client IP. */
    public const int MAX_FAILURES = 5;
    public const int LOCK_SECONDS = 15 * 60;
    /**
     * Argon2id hash of a random, unknown password with the same parameters as Password::ARGON_PARAMS. Checked for
     * unknown nicknames, locked accounts and overlong passwords, so every attempt takes the same time.
     */
    private const string DUMMY_HASH = '$argon2id$v=19$m=16384,t=6,p=4$L1l2MUZwMWRKdFVid0Q5Zw$Z7ZTWua1B96St5P7ECqLdtgQokuebH2THO/IQRVYmtw';
    /** One message for unknown nickname, wrong password and lock, so nobody can find out which nicknames exist */
    public const string ERROR = 'Nickname oder Passwort ist falsch. Nach mehreren Fehlversuchen ist der Login für 15 Minuten gesperrt.';
    public const string BANNED = 'Du bist gebannt!';

    /**
     * @param list<string> $sessionColumns optional extra scalar columns copied into Session::login()
     */
    public function __construct(
        private Database $db,
        private array $sessionColumns = [],
    ) {
        foreach ($sessionColumns as $column) {
            self::assertIdentifier($column);
        }
    }

    /**
     * Check nickname and password and log in to $session. Returns null on success, otherwise the message to show.
     * Call outside an active transaction: countAttempt() and the post-verify check open their own transactions.
     */
    public function attempt(string $nick, string $password, Session $session): ?string
    {
        $normalizedNick = Users::normalizeNick($nick);
        $account = $this->db->one(
            'SELECT `id`, `password`, `password_version` FROM `' . self::TABLE . '` WHERE `nick` = ? LIMIT 1',
            [$normalizedNick],
        );

        if ($account === null || !$this->countAttempt((int) $account['id'])) {
            $this->dummyVerify();
            return self::ERROR;
        }
        $id = (int) $account['id'];
        $hash = (string) $account['password'];
        $expectedVersion = (int) $account['password_version'];
        if (strlen($password) > Password::MAX_LENGTH) {
            $this->dummyVerify();
            return self::ERROR;   // already counted
        }
        if (!password_verify($password, $hash)) {
            return self::ERROR;   // already counted
        }

        // Compute any Argon2id upgrade hash outside the row lock
        $rehashed = Password::needsRehash($hash) ? Password::hash($password) : null;

        $columns = ['password', 'password_version', 'banned'];
        foreach ($this->sessionColumns as $column) {
            if (!in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }
        $select = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));

        /** @var array{status: 'ok', values: array<string, scalar>}|array{status: 'error'|'banned'} $outcome */
        $outcome = $this->db->transaction(function () use ($id, $normalizedNick, $hash, $expectedVersion, $rehashed, $select): array {
            $current = $this->db->one(
                'SELECT ' . $select . ' FROM `' . self::TABLE . '` WHERE `id` = ? AND `nick` = ? FOR UPDATE',
                [$id, $normalizedNick],
            );
            if ($current === null || (int) $current['password_version'] !== $expectedVersion) {
                return ['status' => 'error'];
            }

            if ((int) $current['banned'] !== 0) {
                // Undo the pre-counted failure (also for banned accounts) and reveal ban only after correct password
                $this->db->query(
                    'UPDATE `' . self::TABLE . '` SET `login_failures` = 0, `login_locked_until` = NULL WHERE `id` = ?',
                    [$id],
                );
                return ['status' => 'banned'];
            }

            // A concurrent login can upgrade the same password without bumping its version. Keep its hash.
            if ($rehashed !== null && (string) $current['password'] === $hash) {
                $this->db->query(
                    'UPDATE `' . self::TABLE . '` SET `password` = ?, `login_failures` = 0, `login_locked_until` = NULL, `last_login` = CURRENT_TIMESTAMP WHERE `id` = ?',
                    [$rehashed, $id],
                );
            } else {
                $this->db->query(
                    'UPDATE `' . self::TABLE . '` SET `login_failures` = 0, `login_locked_until` = NULL, `last_login` = CURRENT_TIMESTAMP WHERE `id` = ?',
                    [$id],
                );
            }

            /** @var array<string, scalar> $sessionValues */
            $sessionValues = [];
            foreach ($this->sessionColumns as $column) {
                $val = $current[$column] ?? null;
                if (is_scalar($val)) {
                    $sessionValues[$column] = $val;
                }
            }
            return ['status' => 'ok', 'values' => $sessionValues];
        });

        if ($outcome['status'] === 'error') {
            return self::ERROR;
        }
        if ($outcome['status'] === 'banned') {
            return self::BANNED;
        }

        $session->login($id, $expectedVersion, $outcome['values']);
        return null;
    }

    /**
     * Confirm the current password of a logged-in user before sensitive changes (password, e-mail, account
     * deletion). Wrong passwords count towards the same atomic lock as at login, so a taken-over session cannot
     * be used to brute-force it. Call outside an active transaction: countAttempt() and the post-verify check open
     * their own transactions.
     */
    public function confirm(int $userId, string $password): bool
    {
        $account = $this->db->one(
            'SELECT `id`, `password`, `password_version` FROM `' . self::TABLE . '` WHERE `id` = ? LIMIT 1',
            [$userId],
        );
        if ($account === null || !$this->countAttempt($userId)) {
            $this->dummyVerify();
            return false;
        }
        if (strlen($password) > Password::MAX_LENGTH) {
            $this->dummyVerify();
            return false;   // already counted
        }
        $hash = (string) $account['password'];
        $expectedVersion = (int) $account['password_version'];
        if (!password_verify($password, $hash)) {
            return false;   // already counted
        }

        return $this->db->transaction(function () use ($userId, $expectedVersion): bool {
            $current = $this->db->one(
                'SELECT `password_version`, `banned` FROM `' . self::TABLE . '` WHERE `id` = ? FOR UPDATE',
                [$userId],
            );
            if (
                $current === null
                || (int) $current['banned'] !== 0
                || (int) $current['password_version'] !== $expectedVersion
            ) {
                return false;
            }
            $this->db->query(
                'UPDATE `' . self::TABLE . '` SET `login_failures` = 0, `login_locked_until` = NULL WHERE `id` = ?',
                [$userId],
            );
            return true;
        });
    }

    /**
     * Load the authenticated user of $session from `users`, or null for visitors. Logs out and returns null if the
     * account no longer exists, has a nonzero `banned` flag, or its `password_version` differs from the session.
     * Returns only `id`, `nick`, and any requested `$extraColumns`.
     *
     * @param list<string> $extraColumns
     * @return ($extraColumns is array{} ? array{id: int, nick: string}|null : array{id: int, nick: string, ...<string, mixed>}|null)
     */
    public function currentUser(Session $session, array $extraColumns = []): ?array
    {
        foreach ($extraColumns as $column) {
            self::assertIdentifier($column);
        }
        $id = $session->userId();
        if ($id === null) {
            return null;
        }

        $columns = ['id', 'nick', 'password_version', 'banned'];
        foreach ($extraColumns as $column) {
            if (!in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }
        $select = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
        $row = $this->db->one('SELECT ' . $select . ' FROM `' . self::TABLE . '` WHERE `id` = ? LIMIT 1', [$id]);
        if (
            $row === null
            || (int) $row['banned'] !== 0
            || (int) $row['password_version'] !== $session->passwordVersion()
        ) {
            $session->logout();
            return null;
        }

        $base = [
            'id' => $id,
            'nick' => (string) $row['nick'],
        ];
        if ($extraColumns === []) {
            return $base;
        }
        $user = $base;
        foreach ($extraColumns as $column) {
            if ($column !== 'id' && $column !== 'nick') {
                $user[$column] = $row[$column] ?? null;
            }
        }
        /** @var array{id: int, nick: string, ...<string, mixed>} $user */
        return $user;
    }

    /**
     * Counts an attempt as a failure before the password is checked, and locks the account with the
     * MAX_FAILURES-th. False if it is locked: then the password must not be checked. Counting first, with the
     * account row locked, means attempts sent at the same time can't all see the same count: at most
     * MAX_FAILURES passwords are checked before the lock, however many arrive at once. A lock that is over
     * starts the count again.
     */
    private function countAttempt(int $id): bool
    {
        return $this->db->transaction(function () use ($id): bool {
            $now = now()->getTimestamp();
            $row = $this->db->one(
                'SELECT `login_failures`, `login_locked_until` FROM `' . self::TABLE . '` WHERE `id` = ? FOR UPDATE',
                [$id],
            );
            if ($row === null || ($row['login_locked_until'] !== null && (int) $row['login_locked_until'] > $now)) {
                return false;
            }
            $failures = ($row['login_locked_until'] === null ? (int) $row['login_failures'] : 0) + 1;
            $this->db->query(
                'UPDATE `' . self::TABLE . '` SET `login_failures` = ?, `login_locked_until` = ? WHERE `id` = ?',
                [$failures, $failures >= self::MAX_FAILURES ? $now + self::LOCK_SECONDS : null, $id],
            );
            return true;
        });
    }

    private function dummyVerify(): void
    {
        // @phpstan-ignore function.resultUnused (only called for its running time)
        password_verify('x', self::DUMMY_HASH);
    }

    private static function assertIdentifier(string $identifier): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier: {$identifier}");
        }
    }
}
