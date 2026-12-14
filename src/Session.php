<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * The login session (Symfony's Session on PHP's native sessions), stored in the database table `sessions`, so
 * logins survive deployments (a new container) and work with more than one container. It only exists after login:
 * visitors get no session and no cookie (privacy policy). Only the user ID and password version (plus optional
 * login-time snapshots) are kept; everything else about the user is read from the database on every request, so
 * changes, bans and deleted accounts take effect at once.
 *
 * Created for every web request by the front controller, but the session itself is only resumed when the browser
 * sent a session cookie, and only when something asks for it, so requests that don't need it don't touch it.
 */
final class Session
{
    public const string COOKIE = 'PHPSESSID';
    /** Table of the stored sessions, in PdoSessionHandler's default columns */
    public const string TABLE = 'sessions';
    /** Seconds without a request after which a session ends (180 minutes) */
    public const int LIFETIME = 10800;
    private const string USER_ID_KEY = 'user_id';
    private const string PASSWORD_VERSION_KEY = 'password_version';
    private const string CSRF_KEY = 'csrf_token';

    /**
     * Same cookie settings everywhere: different settings in different places create two PHPSESSID cookies (with
     * and without Domain), and PHP then reads the wrong one.
     */
    private const array OPTIONS = [
        'name' => self::COOKIE,
        'cookie_lifetime' => 0,
        'cookie_path' => '/',
        'cookie_domain' => '',      // host-only cookie
        'cookie_secure' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'lax',
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'gc_maxlifetime' => self::LIFETIME,
        // expired sessions are deleted by the cron job cron:cleanup-sessions, not during requests
        'gc_probability' => 0,
        // no caching headers from the session; the front controller marks the response instead
        'cache_limiter' => '0',
    ];

    private ?SymfonySession $session = null;
    /** Logged out in this request: the session is gone and is not resumed again. */
    private bool $ended = false;

    /**
     * @param Closure(): SessionStorageInterface $storage      creates the storage when the session is first needed
     * @param bool                               $cookieSent   did the browser send a session cookie?
     * @param string                             $legacyDomain the host the old login code set the cookie for ('' to skip)
     */
    public function __construct(
        private readonly Closure $storage,
        private readonly bool $cookieSent,
        private readonly string $legacyDomain = '',
    ) {
    }

    /**
     * The session of a web request, stored in $db. It shares the application's connection, so the handler locks a
     * session with GET_LOCK() (held until the session is written at the end of the request, like the file lock
     * before), not with a transaction that the application's own queries would end up in.
     */
    public static function fromRequest(Request $request, Database $db): self
    {
        return new self(
            static fn (): SessionStorageInterface => new NativeSessionStorage(self::OPTIONS, new PdoSessionHandler($db->pdo(), [
                'db_table' => self::TABLE,
                'lock_mode' => PdoSessionHandler::LOCK_ADVISORY,
            ])),
            $request->cookies->has(self::COOKIE),
            (string) $request->server->get('SERVER_NAME', ''),
        );
    }

    /**
     * Delete the sessions that have expired (cron:cleanup-sessions). They no longer work anyway: the handler
     * treats an expired session as empty.
     *
     * @return int number of deleted sessions
     */
    public static function deleteExpired(Database $db): int
    {
        return $db->query('DELETE FROM `' . self::TABLE . '` WHERE `sess_lifetime` < UNIX_TIMESTAMP()')->rowCount();
    }

    /**
     * Log in. $values: optional extra snapshot values kept for the whole session (e.g. last_news at login).
     * Reserved keys (user_id, password_version, csrf_token) cannot be overridden through $values.
     *
     * @param array<string, scalar> $values
     * @throws InvalidArgumentException if $userId is not positive or $passwordVersion is negative
     * @throws RuntimeException if session ID rotation fails (the old ID never receives credentials)
     */
    public function login(int $userId, int $passwordVersion, array $values = []): void
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID must be positive');
        }
        if ($passwordVersion < 0) {
            throw new InvalidArgumentException('Password version must be non-negative');
        }
        unset($values[self::USER_ID_KEY], $values[self::PASSWORD_VERSION_KEY], $values[self::CSRF_KEY]);
        $session = $this->session ??= new SymfonySession(($this->storage)());
        $session->start();
        // New session ID on login, so a session ID planted before login (session fixation) becomes useless
        if (!$this->rotate($session)) {
            $this->destroy($session);
            throw new RuntimeException('Failed to rotate session ID on login');
        }
        $session->replace([self::USER_ID_KEY => $userId, self::PASSWORD_VERSION_KEY => $passwordVersion] + $values);
        $this->ended = false;
        $this->expireLegacyCookie();
    }

    /**
     * Update the stored password version of an authenticated session after a password change committed, rotating
     * the session ID while preserving user_id, csrf_token and any login-time snapshot values so other open tabs
     * in the same browser keep working while other sessions are revoked.
     *
     * If the session lacks a valid user ID or password version, or if session ID rotation fails, the session is
     * cleared and destroyed so the old session ID never receives the new version and a fresh sign-in is required.
     */
    public function refreshPasswordVersion(int $newVersion): void
    {
        if ($newVersion < 0) {
            throw new InvalidArgumentException('Password version must be non-negative');
        }
        $session = $this->resumed();
        if ($session === null) {
            return;
        }
        if ($this->userId() === null || $this->passwordVersion() < 0) {
            $this->destroy($session);
            return;
        }
        if (!$this->rotate($session)) {
            $this->destroy($session);
            return;
        }
        $session->set(self::PASSWORD_VERSION_KEY, $newVersion);
        $this->expireLegacyCookie();
    }

    /**
     * Log out: empty and destroy the session and remove its cookie(s), so the browser doesn't keep sending a dead ID.
     * Does nothing if the request brought no session cookie, e.g. a POST from another site (SameSite=Lax):
     * deleting the cookie anyway would let any site log visitors out.
     */
    public function logout(): void
    {
        $session = $this->resumed();
        if ($session === null) {
            return;
        }
        $this->destroy($session);
    }

    /** ID of the logged-in user, or null. Whether the account still exists is checked via Auth::currentUser(). */
    public function userId(): ?int
    {
        $id = $this->resumed()?->get(self::USER_ID_KEY);
        return is_int($id) && $id > 0 ? $id : (is_string($id) && ctype_digit($id) && (int) $id > 0 ? (int) $id : null);
    }

    /** Password version stored in the session, or -1 if missing/invalid (never matches an unsigned DB version). */
    public function passwordVersion(): int
    {
        $version = $this->resumed()?->get(self::PASSWORD_VERSION_KEY);
        if (is_int($version) && $version >= 0) {
            return $version;
        }
        if (is_string($version) && ctype_digit($version)) {
            return (int) $version;
        }
        return -1;
    }

    /** A value stored at login (login()'s $values), or null. */
    public function value(string $key): mixed
    {
        return $this->resumed()?->get($key);
    }

    /**
     * The CSRF token of the session ('' without session); one token for all forms, so several open tabs
     * don't invalidate each other.
     */
    public function csrfToken(): string
    {
        $session = $this->resumed();
        if ($session === null) {
            return '';
        }
        $token = $session->get(self::CSRF_KEY);
        if (!is_string($token) || $token === '') {
            $session->set(self::CSRF_KEY, $token = bin2hex(random_bytes(32)));
        }
        return $token;
    }

    public function isValidCsrfToken(mixed $token): bool
    {
        $expected = $this->csrfToken();
        return $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    /** The session, resumed on first use if the browser sent a session cookie; null for visitors and after logout. */
    private function resumed(): ?SymfonySession
    {
        if ($this->session === null && $this->cookieSent && !$this->ended) {
            $this->session = new SymfonySession(($this->storage)());
            $this->session->start();
        }
        return $this->session;
    }

    private function rotate(SymfonySession $session): bool
    {
        $oldId = $session->getId();
        if (!$session->migrate(true)) {
            return false;
        }
        $newId = $session->getId();
        return $newId !== '' && $newId !== $oldId;
    }

    private function destroy(SymfonySession $session): void
    {
        $session->clear();
        // Destroyed, not invalidate()d: that would start a new (empty) session with a new cookie
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->session = null;
        $this->ended = true;
        if (!headers_sent()) {
            setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        }
        $this->expireLegacyCookie();
    }

    /**
     * The old login code set the session cookie with Domain=<SERVER_NAME> and never deleted it. Browsers keep
     * it next to the host-only cookie and may send it first, so it is removed explicitly.
     */
    private function expireLegacyCookie(): void
    {
        if ($this->legacyDomain !== '' && !headers_sent()) {
            setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'domain' => $this->legacyDomain, 'secure' => true, 'httponly' => true]);
        }
    }
}
