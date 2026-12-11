<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    private function session(bool $cookieSent): Session
    {
        return new Session(function (): MockArraySessionStorage {
            $this->created++;
            return $this->storage;
        }, $cookieSent);
    }

    /** @param array<string, mixed> $values a session that was stored before this request */
    private function resumed(array $values): Session
    {
        $this->storage->setSessionData(['_sf2_attributes' => $values]);
        return $this->session(cookieSent: true);
    }

    public function testVisitorsHaveNoSession(): void
    {
        $session = $this->session(cookieSent: false);
        self::assertNull($session->userId());
        self::assertNull($session->value('u_lastnews'));
        self::assertSame('', $session->csrfToken(), 'no token without session');
        self::assertFalse($session->isValidCsrfToken(''));
        self::assertSame(0, $this->created, 'not even created');
    }

    public function testLoginStartsANewSession(): void
    {
        $session = $this->session(cookieSent: false);
        $session->login(5, ['u_lastnews' => 7]);
        self::assertSame(5, $session->userId());
        self::assertSame(7, $session->value('u_lastnews'));
        self::assertTrue($this->storage->isStarted());
    }

    public function testLoginReplacesAnOldSession(): void
    {
        $session = $this->resumed(['u_id' => 3, 'csrf_token' => 'old', 'other' => 'x']);
        $id = $this->storage->getId();
        $session->login(5);
        self::assertSame(5, $session->userId());
        self::assertNull($session->value('other'));
        self::assertNotSame('old', $session->csrfToken(), 'new token');
        self::assertNotSame($id, $this->storage->getId(), 'new session ID (session fixation)');
    }

    /** @return iterable<string, array{array<string, mixed>, ?int}> */
    public static function storedIds(): iterable
    {
        yield 'logged in' => [['u_id' => 5], 5];
        yield 'no id' => [['other' => true], null];
        yield 'zero' => [['u_id' => 0], null];
        yield 'not a number' => [['u_id' => 'abc'], null];
        yield 'array' => [['u_id' => [5]], null];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('storedIds')]
    public function testUserIdOfAResumedSession(array $values, ?int $expected): void
    {
        self::assertSame($expected, $this->resumed($values)->userId());
    }

    public function testCsrfToken(): void
    {
        $session = $this->resumed(['u_id' => 5]);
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
        $session = $this->resumed(['u_id' => 5]);
        $session->logout();
        self::assertNull($session->userId());
        self::assertSame('', $session->csrfToken());
        self::assertNull($this->resumed([])->value('u_id'), 'stored values removed');
    }
}
