<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Address;
use WkProjects\WebCore\Auth;
use WkProjects\WebCore\Command\PasswordResetsCommand;
use WkProjects\WebCore\Database;
use WkProjects\WebCore\Mail;
use WkProjects\WebCore\Migrations;
use WkProjects\WebCore\PasswordResetMailer;
use WkProjects\WebCore\Session;
use WkProjects\WebCore\Users;

final class ValidationAndGuardsTest extends TestCase
{
    public function testAuthRejectsInvalidSessionColumnIdentifiers(): void
    {
        $db = Database::fromEnv([]);
        $this->expectException(InvalidArgumentException::class);
        new Auth($db, sessionColumns: ['last_news; DROP TABLE users']);
    }

    public function testAuthCurrentUserRejectsInvalidExtraColumnIdentifiers(): void
    {
        $auth = new Auth(Database::fromEnv([]));
        $session = new Session(static fn (): MockArraySessionStorage => new MockArraySessionStorage(), cookieSent: false);

        $this->expectException(InvalidArgumentException::class);
        $auth->currentUser($session, extraColumns: ['bad-column']);
    }

    public function testUsersNicknameNormalizationAndValidation(): void
    {
        self::assertSame('Lou', Users::normalizeNick(" \tLou\n "));
        self::assertSame('empty', Users::nickProblem(''));
        self::assertSame('empty', Users::nickProblem(" \t\r\n\0 "));
        self::assertNull(Users::nickProblem('  ' . str_repeat('ä', Users::MAX_NICK) . '  '));
        self::assertSame('too_long', Users::nickProblem(str_repeat('ä', Users::MAX_NICK + 1)));
    }

    public function testPasswordResetMailerRejectsEmptySiteUrl(): void
    {
        $mailer = new PasswordResetMailer(
            Database::fromEnv([]),
            new Mail('', new Address('system@example.org')),
            '',
            'example.org',
            static fn (string $r, array $p = []): string => "/{$r}",
        );

        $this->expectException(RuntimeException::class);
        $mailer->sendLinks();
    }

    public function testPasswordResetsCommandFailsOnEmptySiteUrl(): void
    {
        $mailer = new PasswordResetMailer(
            Database::fromEnv([]),
            new Mail('', new Address('system@example.org')),
            '',
            'example.org',
            static fn (string $r, array $p = []): string => "/{$r}",
        );
        $command = new PasswordResetsCommand($mailer);

        $previousLog = ini_get('error_log');
        $logFile = tempnam(sys_get_temp_dir(), 'webcore-log-');
        ini_set('error_log', $logFile !== false ? $logFile : '/dev/null');
        try {
            $exit = $command(new BufferedOutput());
        } finally {
            ini_set('error_log', is_string($previousLog) ? $previousLog : '');
            if ($logFile !== false) {
                $logged = (string) file_get_contents($logFile);
                @unlink($logFile);
            } else {
                $logged = '';
            }
        }

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('COOLIFY_URL', $logged);
    }

    public function testMigrationsFilesValidation(): void
    {
        $dir = sys_get_temp_dir() . '/webcore-mig-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        try {
            file_put_contents($dir . '/0002-second.sql', 'SELECT 1;');
            file_put_contents($dir . '/0001-first.sql', 'SELECT 1;');
            file_put_contents($dir . '/README.md', '# ignored');

            $migrations = new Migrations(Database::fromEnv([]), $dir);
            self::assertSame(['0001-first.sql', '0002-second.sql'], $migrations->files());

            file_put_contents($dir . '/bad_name.sql', 'SELECT 1;');
            $this->expectException(RuntimeException::class);
            $migrations->files();
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }
}
