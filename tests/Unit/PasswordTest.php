<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WkProjects\WebCore\Password;

final class PasswordTest extends TestCase
{
    public function testHashVerifiesAndUsesCurrentParameters(): void
    {
        $hash = Password::hash('geheim123');
        self::assertTrue(password_verify('geheim123', $hash));
        self::assertFalse(password_verify('falsch', $hash));
        self::assertFalse(Password::needsRehash($hash));
    }

    public function testOldHashesNeedRehash(): void
    {
        self::assertTrue(Password::needsRehash(password_hash('x', PASSWORD_BCRYPT)));
    }

    public function testProblemValidation(): void
    {
        self::assertNull(Password::problem('geheim123', 'geheim123'));
        self::assertNull(Password::problem(str_repeat('a', Password::MIN_LENGTH), str_repeat('a', Password::MIN_LENGTH)));
        self::assertNull(Password::problem(str_repeat('a', Password::MAX_LENGTH), str_repeat('a', Password::MAX_LENGTH)));

        self::assertStringContainsString('nicht identisch', (string) Password::problem('geheim123', 'anderes123'));
        self::assertStringContainsString('mindestens ' . Password::MIN_LENGTH, (string) Password::problem('kurz', 'kurz'));

        $tooLong = str_repeat('a', Password::MAX_LENGTH + 1);
        self::assertStringContainsString('höchstens ' . Password::MAX_LENGTH, (string) Password::problem($tooLong, $tooLong));
    }
}
