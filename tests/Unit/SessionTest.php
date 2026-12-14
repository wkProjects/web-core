<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use WkProjects\WebCore\Session;

final class SessionTest extends TestCase
{
    private MockArraySessionStorage $storage;
    private int $created = 0;

    protected function setUp(): void
    {
        $this->storage = new MockArraySessionStorage();
        $this->created = 0;
    }

    private function session(bool $cookieSent, ?MockArraySessionStorage $storage = null): Session
    {
        $target = $storage ?? $this->storage;
        return new Session(function () use ($target): MockArraySessionStorage {
            $this->created++;
            return $target;
        }, $cookieSent);
    }

    /** @param array<string, mixed> $values a session that was stored before this request */
    private function resumed(array $values, ?MockArraySessionStorage $storage = null): Session
    {
        $target = $storage ?? $this->storage;
        $target->setSessionData(['_sf2_attributes' => $values]);
        return $this->session(cookieSent: true, storage: $target);
    }

    private function nonRotatingStorage(bool $returnValue): MockArraySessionStorage
    {
        return new class ($returnValue) extends MockArraySessionStorage {
            public function __construct(private readonly bool $result)
            {
                parent::__construct();
            }

            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                if (!$this->started) {
                    $this->start();
                }
                return $this->result;
            }
        };
    }

    public function testVisitorsHaveNoSession(): void
    {
        $session = $this->session(cookieSent: false);
        self::assertNull($session->userId());
        self::assertSame(-1, $session->passwordVersion());
        self::assertNull($session->value('last_news'));
        self::assertSame('', $session->csrfToken(), 'no token without session');
        self::assertFalse($session->isValidCsrfToken(''));
        $session->refreshPasswordVersion(1);
        self::assertSame(0, $this->created, 'not even created');
    }

    public function testLoginStartsANewSessionWithVersionAndSnapshot(): void
    {
        $session = $this->session(cookieSent: false);
        $session->login(5, 0, ['last_news' => 7, 'user_id' => 99, 'password_version' => 99, 'csrf_token' => 'planted']);
        self::assertSame(5, $session->userId());
        self::assertSame(0, $session->passwordVersion());
        self::assertSame(7, $session->value('last_news'));
        self::assertNotSame('planted', $session->csrfToken());
        self::assertTrue($this->storage->isStarted());
    }

    public function testLoginRejectsNonPositiveUserId(): void
    {
        $session = $this->session(cookieSent: false);
        $this->expectException(InvalidArgumentException::class);
        $session->login(0, 0);
    }

    public function testLoginRejectsNegativeVersion(): void
    {
        $session = $this->session(cookieSent: false);
        $this->expectException(InvalidArgumentException::class);
        $session->login(1, -1);
    }

    public function testLoginReplacesAnOldSession(): void
    {
        $session = $this->resumed(['user_id' => 3, 'password_version' => 1, 'csrf_token' => 'old', 'other' => 'x']);
        $id = $this->storage->getId();
        $session->login(5, 2);
        self::assertSame(5, $session->userId());
        self::assertSame(2, $session->passwordVersion());
        self::assertNull($session->value('other'));
        self::assertNotSame('old', $session->csrfToken(), 'new token');
        self::assertNotSame($id, $this->storage->getId(), 'new session ID (session fixation)');
    }

    public function testLoginFailsAndNeverWritesCredentialsWhenRotationFails(): void
    {
        foreach ([false, true] as $regenerateReturn) {
            $storage = $this->nonRotatingStorage($regenerateReturn);
            $storage->setId('planted-session-id');
            $session = $this->resumed(['other' => 'pre-login'], $storage);

            try {
                $session->login(5, 0, ['last_news' => 7]);
                self::fail('Expected RuntimeException when session ID rotation fails');
            } catch (RuntimeException) {
            }

            self::assertNull($session->userId(), 'session cleared in memory');
            self::assertSame(-1, $session->passwordVersion());

            // Resuming the same storage afterwards must see no credentials on the old session ID
            $after = $this->session(cookieSent: true, storage: $storage);
            self::assertNull($after->userId(), 'old session ID never received user_id');
            self::assertSame(-1, $after->passwordVersion(), 'old session ID never received password_version');
            self::assertNull($after->value('last_news'));
        }
    }

    public function testRefreshPasswordVersionRotatesIdAndPreservesCsrfAndSnapshots(): void
    {
        $session = $this->resumed(['user_id' => 5, 'password_version' => 2, 'last_news' => 11]);
        $tokenBefore = $session->csrfToken();
        $idBefore = $this->storage->getId();

        $session->refreshPasswordVersion(3);

        self::assertSame(5, $session->userId());
        self::assertSame(3, $session->passwordVersion());
        self::assertSame(11, $session->value('last_news'));
        self::assertSame($tokenBefore, $session->csrfToken(), 'CSRF token preserved so other open tabs continue working');
        self::assertTrue($session->isValidCsrfToken($tokenBefore));
        self::assertNotSame($idBefore, $this->storage->getId(), 'session ID rotated');
    }

    public function testRefreshPasswordVersionClearsSessionWhenRotationFails(): void
    {
        foreach ([false, true] as $regenerateReturn) {
            $storage = $this->nonRotatingStorage($regenerateReturn);
            $storage->setId('existing-session-id');
            $session = $this->resumed(['user_id' => 5, 'password_version' => 2, 'last_news' => 11], $storage);

            $session->refreshPasswordVersion(3);

            self::assertNull($session->userId(), 'failed rotation logs out current session');
            self::assertSame(-1, $session->passwordVersion());

            $after = $this->session(cookieSent: true, storage: $storage);
            self::assertNull($after->userId(), 'old session ID cleared and requires fresh sign-in');
            self::assertSame(-1, $after->passwordVersion(), 'old session ID never received new password_version');
        }
    }

    public function testRefreshPasswordVersionRejectsUnversionedOrUnauthenticatedSessions(): void
    {
        // Session containing only user_id (missing password_version) must be cleared, not upgraded
        $unversioned = $this->resumed(['user_id' => 5]);
        $unversioned->refreshPasswordVersion(1);
        self::assertNull($unversioned->userId(), 'unversioned session cleared');
        self::assertSame(-1, $unversioned->passwordVersion());
        self::assertNull($this->session(cookieSent: true)->userId(), 'cleared in storage too');

        // Session with invalid password_version is cleared too
        $invalidVersion = $this->resumed(['user_id' => 5, 'password_version' => 'invalid']);
        $invalidVersion->refreshPasswordVersion(1);
        self::assertNull($invalidVersion->userId());
        self::assertSame(-1, $invalidVersion->passwordVersion());

        // Session without user_id is cleared
        $unauthenticated = $this->resumed(['other' => 'x']);
        $unauthenticated->refreshPasswordVersion(1);
        self::assertNull($unauthenticated->value('other'));
        self::assertSame(-1, $unauthenticated->passwordVersion());

        $this->expectException(InvalidArgumentException::class);
        $unauthenticated->refreshPasswordVersion(-1);
    }

    /** @return iterable<string, array{array<string, mixed>, ?int}> */
    public static function storedIds(): iterable
    {
        yield 'logged in' => [['user_id' => 5], 5];
        yield 'numeric string' => [['user_id' => '5'], 5];
        yield 'legacy u_id ignored' => [['u_id' => 5], null];
        yield 'no id' => [['other' => true], null];
        yield 'zero' => [['user_id' => 0], null];
        yield 'not a number' => [['user_id' => 'abc'], null];
        yield 'array' => [['user_id' => [5]], null];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('storedIds')]
    public function testUserIdOfAResumedSession(array $values, ?int $expected): void
    {
        self::assertSame($expected, $this->resumed($values)->userId());
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function storedVersions(): iterable
    {
        yield 'zero' => [['user_id' => 5, 'password_version' => 0], 0];
        yield 'positive' => [['user_id' => 5, 'password_version' => 4], 4];
        yield 'numeric string' => [['user_id' => 5, 'password_version' => '4'], 4];
        yield 'missing' => [['user_id' => 5], -1];
        yield 'negative' => [['user_id' => 5, 'password_version' => -2], -1];
        yield 'invalid' => [['user_id' => 5, 'password_version' => 'abc'], -1];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('storedVersions')]
    public function testPasswordVersionOfAResumedSession(array $values, int $expected): void
    {
        self::assertSame($expected, $this->resumed($values)->passwordVersion());
    }

    public function testCsrfToken(): void
    {
        $session = $this->resumed(['user_id' => 5, 'password_version' => 0]);
        $token = $session->csrfToken();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertSame($token, $session->csrfToken(), 'stays the same within a session');
        self::assertTrue($session->isValidCsrfToken($token));
        self::assertFalse($session->isValidCsrfToken(strrev($token)));
        self::assertFalse($session->isValidCsrfToken(''));
        self::assertFalse($session->isValidCsrfToken(null));
        self::assertFalse($session->isValidCsrfToken([$token]));
        self::assertFalse($session->isValidCsrfToken(123));
    }

    public function testLogoutWithoutCookieDoesNothing(): void
    {
        $this->session(cookieSent: false)->logout();
        self::assertSame(0, $this->created);
    }

    public function testLogoutEndsTheSession(): void
    {
        $session = $this->resumed(['user_id' => 5, 'password_version' => 0]);
        $session->logout();
        self::assertNull($session->userId());
        self::assertSame(-1, $session->passwordVersion());
        self::assertSame('', $session->csrfToken());
        self::assertNull($this->resumed([])->value('user_id'), 'stored values removed');
    }
}
