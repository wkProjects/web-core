<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use WkProjects\WebCore\Mail;

final class MailTest extends TestCase
{
    public function testProblemValidation(): void
    {
        self::assertNull(Mail::problem(''));
        self::assertNull(Mail::problem('user@example.org'));
        self::assertStringContainsString('kein gültiges Format', (string) Mail::problem('not-an-email'));
        self::assertStringContainsString('höchstens ' . Mail::MAX_LENGTH, (string) Mail::problem(str_repeat('a', Mail::MAX_LENGTH) . '@x.de'));
    }

    public function testSendPassesPlainTextEmailToMailer(): void
    {
        $sent = [];
        $stub = new class ($sent) implements MailerInterface {
            /** @param list<RawMessage> $sent */
            public function __construct(public array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->sent[] = $message;
            }
        };

        $mail = new Mail('', new Address('system@example.org', 'System'), $stub);
        $mail->send('alice@example.org', 'Betreff', 'Hallo Welt');

        self::assertCount(1, $sent);
        $email = $sent[0];
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('system@example.org', $email->getFrom()[0]->getAddress());
        self::assertSame('alice@example.org', $email->getTo()[0]->getAddress());
        self::assertSame('Betreff', $email->getSubject());
        self::assertSame('Hallo Welt', $email->getTextBody());
    }

    public function testMissingDsnThrowsOnlyWhenSending(): void
    {
        $mail = Mail::fromEnv([], new Address('system@example.org'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MAILER_DSN is not set');
        $mail->send('alice@example.org', 'Subj', 'Body');
    }
}
