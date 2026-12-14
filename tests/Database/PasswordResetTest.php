<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Database;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use WkProjects\WebCore\Auth;
use WkProjects\WebCore\Command\PasswordResetsCommand;
use WkProjects\WebCore\Mail;
use WkProjects\WebCore\Password;
use WkProjects\WebCore\PasswordReset;
use WkProjects\WebCore\PasswordResetMailer;
use WkProjects\WebCore\Session;

final class PasswordResetTest extends DatabaseTestCase
{
    private MockClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock('2026-06-01 12:00:00 UTC');
        Clock::set($this->clock);

        $this->createAccountSchema();

        $hash = Password::hash('oldpass123');
        $this->db->query('INSERT INTO `users` (`nick`, `mail`, `password`) VALUES (?, ?, ?)', ['alice', 'alice@example.org', $hash]);
        $this->db->query('INSERT INTO `users` (`nick`, `mail`, `password`) VALUES (?, ?, ?)', ['bob', 'bob@example.org', $hash]);
        // Multiple accounts with empty mail are permitted by mail_key
        $this->db->query('INSERT INTO `users` (`nick`, `mail`, `password`) VALUES (?, ?, ?)', ['nomail1', '', $hash]);
        $this->db->query('INSERT INTO `users` (`nick`, `mail`, `password`) VALUES (?, ?, ?)', ['nomail2', '', $hash]);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        parent::tearDown();
    }

    public function testEndToEndQueueMailVersionIncrementAndSessionRevocation(): void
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

        $auth = new Auth($this->db);
        $activeSession = new Session(static fn (): MockArraySessionStorage => new MockArraySessionStorage(), cookieSent: false);
        self::assertNull($auth->attempt('alice', 'oldpass123', $activeSession));
        self::assertSame(0, $activeSession->passwordVersion());

        $reset = new PasswordReset($this->db);
        // Duplicate requests in same batch are deduplicated case-insensitively; empty-mail accounts receive nothing
        $reset->queueRequest('alice@example.org');
        $reset->queueRequest('ALICE@example.org');
        $reset->queueRequest('bob');
        $reset->queueRequest('nomail1');

        $mailer = new PasswordResetMailer(
            $this->db,
            new Mail('', new Address('system@example.org', 'Site'), $stubMailer),
            'https://example.org',
            'example.org',
            static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
        );
        $output = new BufferedOutput();
        $exit = (new PasswordResetsCommand($mailer))($output);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('2 Mail(s) verschickt.', $output->fetch());
        self::assertCount(2, $sent);
        self::assertSame('Neues Passwort für example.org', $sent[0]->getSubject());

        // Extract token from alice's email body
        if (preg_match('~https://example\.org/passwort/([0-9a-f]{64})~', (string) $sent[0]->getTextBody(), $m) !== 1) {
            self::fail('Expected password reset link in email body');
        }
        $token = $m[1];

        // Within RESEND_AFTER (10 min): no second mail sent
        $reset->queueRequest('alice');
        $result = $mailer->sendLinks();
        self::assertSame(0, $result['sent']);

        // Set lockout on alice to verify reset clears it and bumps password_version
        $this->db->query(
            'UPDATE `users` SET `login_failures` = 5, `login_locked_until` = ? WHERE `id` = 1',
            [$this->clock->now()->getTimestamp() + 900],
        );

        $account = $reset->accountForToken($token);
        self::assertSame(['id' => 1, 'nick' => 'alice'], $account);
        self::assertTrue($reset->resetPassword($token, 1, 'newpass1234'));
        // Token is single-use
        self::assertFalse($reset->resetPassword($token, 1, 'another1234'));
        self::assertNull($reset->accountForToken($token));

        $row = $this->db->one('SELECT * FROM `users` WHERE `id` = 1');
        self::assertNotNull($row);
        self::assertTrue(password_verify('newpass1234', (string) $row['password']));
        self::assertSame(1, $row['password_version']);
        self::assertSame(0, $row['login_failures']);
        self::assertNull($row['login_locked_until']);

        // Existing session is immediately invalidated on next currentUser() check
        self::assertNull($auth->currentUser($activeSession));
        self::assertNull($activeSession->userId());
    }

    public function testConcurrentTrailingSpaceMailChangeAbortsTokenStorageAndSend(): void
    {
        // Legacy stored address with a trailing space
        $this->db->query('UPDATE `users` SET `mail` = ? WHERE `id` = 1', ['alice@example.org ']);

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

        $reset = new PasswordReset($this->db);
        $reset->queueRequest('alice');

        // Mutate alice's stored email (removing the trailing space) right after SELECT and right before UPDATE
        $other = $this->secondConnection();
        $innerClock = $this->clock;
        $mutated = false;
        Clock::set(new class ($innerClock, $other, $mutated) implements ClockInterface {
            public function __construct(
                private readonly ClockInterface $inner,
                private readonly \WkProjects\WebCore\Database $other,
                private bool &$mutated,
            ) {
            }

            public function now(): DateTimeImmutable
            {
                if (!$this->mutated) {
                    $this->mutated = true;
                    $this->other->query('UPDATE `users` SET `mail` = ? WHERE `id` = 1', ['alice@example.org']);
                }
                return $this->inner->now();
            }

            public function sleep(float|int $seconds): void
            {
                $this->inner->sleep($seconds);
            }

            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        });

        $mailer = new PasswordResetMailer(
            $this->db,
            new Mail('', new Address('system@example.org', 'Site'), $stubMailer),
            'https://example.org',
            'example.org',
            static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
        );
        $result = $mailer->sendLinks();

        self::assertTrue($mutated);
        self::assertSame(['locked' => false, 'requests' => 1, 'sent' => 0, 'failed' => 0], $result);
        self::assertSame([], $sent, 'no mail sent after trailing-space address change');
        self::assertNull($this->db->value('SELECT `reset_hash` FROM `users` WHERE `id` = 1'));
        self::assertNull($this->db->value('SELECT `reset_expires` FROM `users` WHERE `id` = 1'));
    }

    public function testExpiredTokenIsRejectedAtResetTime(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->db->query(
            'UPDATE `users` SET `reset_hash` = ?, `reset_expires` = ? WHERE `id` = 1',
            [hash('sha256', $token), $this->clock->now()->getTimestamp() + 60],
        );

        $reset = new PasswordReset($this->db);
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

        $reset = new PasswordReset($this->db);
        $reset->queueRequest('alice');

        $mailer = new PasswordResetMailer(
            $this->db,
            new Mail('', new Address('system@example.org'), $failingMailer),
            'https://example.org',
            'example.org',
            static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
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
        self::assertStringContainsString('cron:password-resets: mail for user 1 failed', $logged);
        self::assertNull($this->db->value('SELECT `reset_hash` FROM `users` WHERE `id` = 1'));
        self::assertNull($this->db->value('SELECT `reset_expires` FROM `users` WHERE `id` = 1'));
    }

    public function testAdvisoryLockSkipsOverlappingRun(): void
    {
        $reset = new PasswordReset($this->db);
        $reset->queueRequest('alice');

        // Separate connection holds the advisory lock
        $other = $this->secondConnection();
        $lock = $other->value("SELECT CONCAT(DATABASE(), '.password-resets')");
        self::assertSame(1, $other->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $mailer = new PasswordResetMailer(
                $this->db,
                new Mail('', new Address('system@example.org')),
                'https://example.org',
                'example.org',
                static fn (string $r, array $p = []): string => '/passwort/' . ($p['token'] ?? ''),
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
