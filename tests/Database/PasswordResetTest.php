<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use WkProjects\WebCore\Command\PasswordResetsCommand;
use WkProjects\WebCore\Mail;
use WkProjects\WebCore\Password;
use WkProjects\WebCore\PasswordReset;
use WkProjects\WebCore\PasswordResetMailer;

final class PasswordResetTest extends DatabaseTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-06-01 12:00:00 UTC');
        Clock::set($this->clock);

        $this->db->script('CREATE TABLE `users` (
            `u_id` int AUTO_INCREMENT PRIMARY KEY,
            `u_nick` varchar(50) NOT NULL,
            `u_mail` varchar(100) NOT NULL,
            `u_pass` varchar(255) NOT NULL,
            `u_reset_hash` char(64) NULL DEFAULT NULL,
            `u_reset_expires` int unsigned NULL DEFAULT NULL,
            `u_login_failures` tinyint unsigned NOT NULL DEFAULT 0,
            `u_login_locked_until` int unsigned NULL DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        CREATE TABLE `reset_requests` (
            `r_id` int AUTO_INCREMENT PRIMARY KEY,
            `r_login` varchar(100) NOT NULL,
            `r_time` int unsigned NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;');

        $hash = Password::hash('oldpass123');
        $this->db->query('INSERT INTO `users` (`u_nick`, `u_mail`, `u_pass`) VALUES (?, ?, ?)', ['alice', 'shared@example.org', $hash]);
        $this->db->query('INSERT INTO `users` (`u_nick`, `u_mail`, `u_pass`) VALUES (?, ?, ?)', ['alice2', 'shared@example.org', $hash]);
        $this->db->query('INSERT INTO `users` (`u_nick`, `u_mail`, `u_pass`) VALUES (?, ?, ?)', ['nomail', '', $hash]);
    }

    protected function tearDown(): void
    {
        Clock::set(new \Symfony\Component\Clock\NativeClock());
        parent::tearDown();
    }

    public function testEndToEndQueueMailAndReset(): void
    {
        $sent = [];
        $stubMailer = new class ($sent) implements MailerInterface {
            /** @param list<Email> $sent */
            public function __construct(public array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if ($message instanceof Email) {
                    $this->sent[] = $message;
                }
            }
        };

        $reset = new PasswordReset($this->db, 'users', 'reset_requests');
        // Duplicate requests in same batch are deduplicated case-insensitively
        $reset->queueRequest('shared@example.org');
        $reset->queueRequest('SHARED@example.org');
        $reset->queueRequest('nomail');

        $mailer = new PasswordResetMailer(
            $this->db,
            new Mail('', new Address('system@example.org', 'Site'), $stubMailer),
            'https://example.org',
            'example.org',
            static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
            'users',
            'reset_requests',
        );
        $output = new BufferedOutput();
        $exit = (new PasswordResetsCommand($mailer))($output);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('2 Mail(s) verschickt.', $output->fetch());
        self::assertCount(2, $sent, 'both accounts sharing the email received a link');
        self::assertSame('Neues Passwort für example.org', $sent[0]->getSubject());

        // Extract token from first email body
        if (preg_match('~https://example\.org/passwort/([0-9a-f]{64})~', (string) $sent[0]->getTextBody(), $m) !== 1) {
            self::fail('Expected password reset link in email body');
        }
        $token = $m[1];

        // Within RESEND_AFTER (10 min): no second mail sent
        $reset->queueRequest('alice');
        $result = $mailer->sendLinks();
        self::assertSame(0, $result['sent']);

        // Set lockout on alice to verify reset clears it
        $this->db->query('UPDATE `users` SET `u_login_failures` = 5, `u_login_locked_until` = ? WHERE `u_id` = 1', [$this->clock->now()->getTimestamp() + 900]);

        $account = $reset->accountForToken($token);
        self::assertSame(['id' => 1, 'nick' => 'alice'], $account);
        self::assertTrue($reset->resetPassword($token, 1, 'newpass1234'));
        // Token is single-use
        self::assertFalse($reset->resetPassword($token, 1, 'another1234'));
        self::assertNull($reset->accountForToken($token));

        $row = $this->db->one('SELECT * FROM `users` WHERE `u_id` = 1');
        self::assertNotNull($row);
        self::assertTrue(password_verify('newpass1234', (string) $row['u_pass']));
        self::assertSame(0, $row['u_login_failures']);
        self::assertNull($row['u_login_locked_until']);
    }

    public function testExpiredTokenIsRejectedAtResetTime(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->query(
            'UPDATE `users` SET `u_reset_hash` = ?, `u_reset_expires` = ? WHERE `u_id` = 1',
            [hash('sha256', $token), $this->clock->now()->getTimestamp() + 60],
        );

        $reset = new PasswordReset($this->db, 'users', 'reset_requests');
        self::assertNotNull($reset->accountForToken($token));

        // Token expires before submit completes
        $this->clock->sleep(61);
        self::assertFalse($reset->resetPassword($token, 1, 'newpass1234'));
        self::assertNull($reset->accountForToken($token));
    }

    public function testFailedSmtpRollsBackHashAndFailsCommand(): void
    {
        $failingMailer = new class () implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new RuntimeException('SMTP unreachable');
            }
        };

        $reset = new PasswordReset($this->db, 'users', 'reset_requests');
        $reset->queueRequest('alice');

        $mailer = new PasswordResetMailer(
            $this->db,
            new Mail('', new Address('system@example.org'), $failingMailer),
            'https://example.org',
            'example.org',
            static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
            'users',
            'reset_requests',
        );

        $previousLog = ini_get('error_log');
        $logFile = tempnam(sys_get_temp_dir(), 'webcore-log-');
        ini_set('error_log', $logFile !== false ? $logFile : '/dev/null');
        try {
            $output = new BufferedOutput();
            $exit = (new PasswordResetsCommand($mailer))($output);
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
        self::assertStringContainsString('1 Mail(s) nicht verschickt', $output->fetch());
        self::assertStringContainsString('cron:password-resets: mail for u_id 1 failed', $logged);
        self::assertNull($this->db->value('SELECT `u_reset_hash` FROM `users` WHERE `u_id` = 1'));
        self::assertNull($this->db->value('SELECT `u_reset_expires` FROM `users` WHERE `u_id` = 1'));
    }

    public function testAdvisoryLockSkipsOverlappingRun(): void
    {
        $reset = new PasswordReset($this->db, 'users', 'reset_requests');
        $reset->queueRequest('alice');

        // Separate connection holds the advisory lock
        $other = new \WkProjects\WebCore\Database([
            'host' => (string) getenv('TEST_DB_HOST'),
            'port' => (int) (getenv('TEST_DB_PORT') ?: 3306),
            'name' => getenv('TEST_DB_NAME') ?: 'webcore_test',
            'user' => getenv('TEST_DB_USER') ?: 'root',
            'pass' => getenv('TEST_DB_PASS') ?: 'root',
            'sslCaFile' => null,
        ]);
        $lock = $other->value("SELECT CONCAT(DATABASE(), '.password-resets')");
        self::assertSame(1, $other->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $mailer = new PasswordResetMailer(
                $this->db,
                new Mail('', new Address('system@example.org')),
                'https://example.org',
                'example.org',
                static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
                'users',
                'reset_requests',
            );
            $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
            $exit = (new PasswordResetsCommand($mailer))($output);

            self::assertSame(Command::SUCCESS, $exit);
            self::assertStringContainsString('Ein anderer Lauf ist noch nicht fertig.', $output->fetch());
            self::assertTrue($this->db->exists('SELECT 1 FROM `reset_requests`'), 'queued request preserved for active run');
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
