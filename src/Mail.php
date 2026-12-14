<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/** E-mail addresses entered in forms, and plain-text mails sent via MAILER_DSN (Symfony Mailer). */
final class Mail
{
    /** Maximum length of an address, as in the database (users.mail) */
    public const int MAX_LENGTH = 100;

    public function __construct(
        private readonly string $dsn,
        private readonly Address $from,
        private ?MailerInterface $mailer = null,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function fromEnv(array $env, Address $from): self
    {
        return new self((string) ($env['MAILER_DSN'] ?? ''), $from);
    }

    /** What is wrong with an address entered in a form, or null if it can be used. Empty is fine (it is optional). */
    public static function problem(string $address): ?string
    {
        return match (true) {
            mb_strlen($address) > self::MAX_LENGTH => 'Die E-Mail-Adresse darf höchstens ' . self::MAX_LENGTH . ' Zeichen lang sein.',
            $address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) === false => 'Die E-Mail-Adresse hat kein gültiges Format.',
            default => null,
        };
    }

    /** Send a plain-text mail. Throws on failure (Symfony Mailer exceptions). */
    public function send(string $to, string $subject, string $text): void
    {
        $this->mailer()->send((new Email())->from($this->from)->to($to)->subject($subject)->text($text));
    }

    /**
     * One mailer per process: the password reset job sends a batch of mails over the same SMTP connection
     * instead of connecting (and logging in) again for every mail. Created on the first mail, so requests that
     * send none need no MAILER_DSN.
     */
    private function mailer(): MailerInterface
    {
        return $this->mailer ??= new Mailer(Transport::fromDsn(
            $this->dsn !== '' ? $this->dsn : throw new \RuntimeException('MAILER_DSN is not set'),
        ));
    }
}
