<?php

declare(strict_types=1);

namespace WkProjects\WebCore\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use WkProjects\WebCore\Database;
use WkProjects\WebCore\Session;

/**
 * Deletes the expired login sessions from the table sessions (Session). Requests don't do it (gc_probability 0),
 * so this has to run regularly, e.g. once an hour; expired sessions don't work even before.
 */
#[AsCommand(self::NAME, 'Löscht abgelaufene Login-Sitzungen')]
final class CleanupSessionsCommand
{
    public const string NAME = 'cron:cleanup-sessions';

    public function __construct(private readonly Database $db)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $output->writeln(Session::deleteExpired($this->db) . ' abgelaufene Sitzungen gelöscht');
        return Command::SUCCESS;
    }
}
