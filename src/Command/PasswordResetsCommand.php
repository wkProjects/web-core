<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use WkProjects\WebCore\PasswordResetMailer;

/** Mails the password reset links requested on /passwort (PasswordResetMailer). Run it every minute. */
#[AsCommand(self::NAME, 'Verschickt die angeforderten Links zum Zurücksetzen des Passworts')]
final class PasswordResetsCommand
{
    public const string NAME = 'cron:password-resets';

    public function __construct(private readonly PasswordResetMailer $mailer)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        if ($this->mailer->siteUrl === '') {
            error_log('cron:password-resets: neither COOLIFY_URL nor DDEV_PRIMARY_URL is set, no reset mails sent');
            return Command::FAILURE;
        }

        $result = $this->mailer->sendLinks();
        if ($result['locked']) {
            $output->writeln('Ein anderer Lauf ist noch nicht fertig.', OutputInterface::VERBOSITY_VERBOSE);
            return Command::SUCCESS;
        }

        // Quiet when there was nothing to do: it runs every minute
        if ($result['sent'] > 0) {
            $output->writeln("{$result['sent']} Mail(s) verschickt.");
        }
        if ($result['failed'] > 0) {
            $output->writeln("{$result['failed']} Mail(s) nicht verschickt, siehe Fehlerlog.");
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }
}
