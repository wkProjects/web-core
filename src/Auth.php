<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use InvalidArgumentException;

use function Symfony\Component\Clock\now;

/**
 * Logging in with nickname and password, starting the login session, and confirming the current password of a
 * logged-in user. Failed attempts are counted atomically under a row lock (FOR UPDATE) before password
 * verification, so parallel requests cannot bypass the lockout.
 */
final readonly class Auth
{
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
     * @param string       $table           account table name (e.g. "users" or "userData")
     * @param string|null  $bannedColumn    optional integer flag column (1 = banned, e.g. "u_banned")
     * @param string|null  $lastLoginColumn optional timestamp column updated on login (e.g. "u_last_login")
     * @param list<string> $sessionColumns  optional extra scalar columns copied into Session::login()
     */
    public function __construct(
        private Database $db,
        private string $table,
        private ?string $bannedColumn = null,
        private ?string $lastLoginColumn = null,
        private array $sessionColumns = [],
    ) {
        self::assertIdentifier($table);
        if ($bannedColumn !== null) {
            self::assertIdentifier($bannedColumn);
        }
        if ($lastLoginColumn !== null) {
            self::assertIdentifier($lastLoginColumn);
        }
        foreach ($sessionColumns as $column) {
            self::assertIdentifier($column);
        }
    }

    /** Check nickname and password and log in to $session. Returns null on success, otherwise the message to show. */
    public function attempt(string $nick, string $password, Session $session): ?string
    {
        $columns = ['u_id', 'u_pass'];
        if ($this->bannedColumn !== null) {
            $columns[] = $this->bannedColumn;
        }
        foreach ($this->sessionColumns as $column) {
            if (!in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }
        $select = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
        $account = $this->db->one("SELECT {$select} FROM `{$this->table}` WHERE `u_nick` = ? LIMIT 1", [$nick]);

        if ($account === null || !$this->countAttempt((int) $account['u_id'])) {
            $this->dummyVerify();
            return self::ERROR;
        }
        $id = (int) $account['u_id'];
        $hash = (string) $account['u_pass'];
        if (strlen($password) > Password::MAX_LENGTH) {
            $this->dummyVerify();
            return self::ERROR;   // already counted
        }
        if (!password_verify($password, $hash)) {
            return self::ERROR;   // already counted
        }

        if ($this->bannedColumn !== null && (int) $account[$this->bannedColumn] === 1) {
            // Undo the pre-counted failure (also for banned accounts) and reveal ban only after correct password
            $this->db->query(
                "UPDATE `{$this->table}` SET `u_login_failures` = 0, `u_login_locked_until` = NULL WHERE `u_id` = ?",
                [$id],
            );
            return self::BANNED;
        }

        $extraSet = $this->lastLoginColumn !== null ? ", `{$this->lastLoginColumn}` = CURRENT_TIMESTAMP" : '';
        $this->db->query(
            "UPDATE `{$this->table}` SET `u_login_failures` = 0, `u_login_locked_until` = NULL{$extraSet} WHERE `u_id` = ?",
            [$id],
        );

        if (Password::needsRehash($hash)) {
            // Only over the hash just checked: a password changed meanwhile (account page, reset link) stays
            $this->db->query(
                "UPDATE `{$this->table}` SET `u_pass` = ? WHERE `u_id` = ? AND `u_pass` = ?",
                [Password::hash($password), $id, $hash],
            );
        }

        /** @var array<string, scalar> $sessionValues */
        $sessionValues = [];
        foreach ($this->sessionColumns as $column) {
            $val = $account[$column] ?? null;
            if (is_scalar($val)) {
                $sessionValues[$column] = $val;
            }
        }
        $session->login($id, $sessionValues);
        return null;
    }

    /**
     * Confirm the current password of a logged-in user before sensitive changes (password, e-mail, account
     * deletion). Wrong passwords count towards the same atomic lock as at login, so a taken-over session cannot
     * be used to brute-force it.
     */
    public function confirm(int $userId, string $password): bool
    {
        $account = $this->db->one("SELECT `u_id`, `u_pass` FROM `{$this->table}` WHERE `u_id` = ? LIMIT 1", [$userId]);
        if ($account === null || !$this->countAttempt($userId)) {
            $this->dummyVerify();
            return false;
        }
        if (strlen($password) > Password::MAX_LENGTH) {
            $this->dummyVerify();
            return false;   // already counted
        }
        if (!password_verify($password, (string) $account['u_pass'])) {
            return false;   // already counted
        }
        $this->db->query(
            "UPDATE `{$this->table}` SET `u_login_failures` = 0, `u_login_locked_until` = NULL WHERE `u_id` = ?",
            [$userId],
        );
        return true;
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
                "SELECT `u_login_failures`, `u_login_locked_until` FROM `{$this->table}` WHERE `u_id` = ? FOR UPDATE",
                [$id],
            );
            if ($row === null || ($row['u_login_locked_until'] !== null && (int) $row['u_login_locked_until'] > $now)) {
                return false;
            }
            $failures = ($row['u_login_locked_until'] === null ? (int) $row['u_login_failures'] : 0) + 1;
            $this->db->query(
                "UPDATE `{$this->table}` SET `u_login_failures` = ?, `u_login_locked_until` = ? WHERE `u_id` = ?",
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
