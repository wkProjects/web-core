<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as SymfonySession;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * The login session (Symfony's Session on PHP's native sessions), stored in the database table `sessions`, so
 * logins survive deployments (a new container) and work with more than one container. It only exists after login:
 * visitors get no session and no cookie (privacy policy). Only the user ID is kept; everything else about the
 * user is read from the database on every request, so changes and deleted accounts take effect at once.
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
     * Log in. $values: more to keep for the whole session, e.g. what the user had already seen at login.
     *
     * @param array<string, scalar> $values
     */
    public function login(int $userId, array $values = []): void
    {
        $session = $this->session ??= new SymfonySession(($this->storage)());
        $session->start();
        // New session ID on login, so a session ID planted before login (session fixation) becomes useless
        $session->migrate(true);
        $session->replace(['u_id' => $userId] + $values);
        $this->ended = false;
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
        $session->clear();
        // Destroyed, not invalidate()d: that would start a new (empty) session with a new cookie
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->session = null;
        $this->ended = true;
        setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        $this->expireLegacyCookie();
    }

    /** ID of the logged-in user, or null. Whether the account still exists is checked by the application. */
    public function userId(): ?int
    {
        $id = $this->resumed()?->get('u_id');
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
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

    /**
     * The old login code set the session cookie with Domain=<SERVER_NAME> and never deleted it. Browsers keep
     * it next to the host-only cookie and may send it first, so it is removed explicitly.
     */
    private function expireLegacyCookie(): void
    {
        if ($this->legacyDomain !== '') {
            setcookie(self::COOKIE, '', ['expires' => 1, 'path' => '/', 'domain' => $this->legacyDomain, 'secure' => true, 'httponly' => true]);
        }
    }
}
