<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

/**
 * What the cron jobs did (table cron_logs), e.g. which chats or bots a cleanup deleted or skipped; read it in the
 * database. A job deletes the entries older than KEEP_DAYS (of all jobs) when it runs.
 */
final readonly class CronLog
{
    public const int KEEP_DAYS = 90;

    /** @param string $command the job's name, e.g. "cron:cleanup-bots" */
    public function __construct(private Database $db, private string $command)
    {
    }

    public function write(string $message): void
    {
        $this->db->query('INSERT INTO `cron_logs` (`command`, `message`) VALUES (?, ?)', [$this->command, $message]);
    }

    /** @return int number of deleted entries */
    public function deleteOld(): int
    {
        return $this->db->query(
            'DELETE FROM `cron_logs` WHERE `timestamp` < CURRENT_DATE() - INTERVAL ? DAY',
            [self::KEEP_DAYS],
        )->rowCount();
    }
}
