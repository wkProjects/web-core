<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use Closure;
use RuntimeException;

use function Symfony\Component\Clock\now;

/**
 * Processes the password reset requests queued by /passwort: looks up the account(s) in `users` by nickname or
 * e-mail address (`mail_key`), creates a one-time token (only its SHA-256 hash is stored) and mails the link.
 * Run every minute via cron:password-resets.
 *
 * Uses a server-wide MariaDB advisory lock so overlapping runs never double-process requests, guards the
 * token update against concurrent e-mail changes (exact binary comparison), and rolls back the stored token
 * if sending the mail fails so the user can request a new link right away.
 */
final readonly class PasswordResetMailer
{
    /** Link valid for 1 hour */
    public const int VALIDITY = 60 * 60;
    /** No new mail while a link is younger than 10 minutes */
    public const int RESEND_AFTER = 10 * 60;
    /** Requests per run, so a flood can't make one run endless */
    public const int BATCH_SIZE = 100;

    /**
     * @param Closure(string, array<string, string|int>): string $path path of a named route
     */
    public function __construct(
        private Database $db,
        private Mail $mail,
        public string $siteUrl,
        private string $siteName,
        private Closure $path,
        private string $routeName = 'password_form',
    ) {
    }

    /**
     * @return array{locked: bool, requests: int, sent: int, failed: int}
     * @throws RuntimeException if $siteUrl is empty
     */
    public function sendLinks(): array
    {
        if ($this->siteUrl === '') {
            throw new RuntimeException('siteUrl is empty; cannot send password reset links');
        }

        // One run at a time: a run that takes longer than a minute (slow mail server) must not process its requests
        // again in the next one, whose second link would make the first mail's link useless. Server-wide, so with
        // the database in the name.
        $lock = $this->db->value("SELECT CONCAT(DATABASE(), '.password-resets')");
        if ($this->db->value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            return ['locked' => true, 'requests' => 0, 'sent' => 0, 'failed' => 0];
        }
        try {
            return ['locked' => false] + $this->process();
        } finally {
            $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return array{requests: int, sent: int, failed: int} */
    private function process(): array
    {
        $requests = $this->db->all(
            'SELECT `id`, `login` FROM `' . PasswordReset::TABLE . '` ORDER BY `id` LIMIT ' . self::BATCH_SIZE,
        );
        $done = [];
        $sent = 0;
        $failed = 0;
        foreach ($requests as $request) {
            // Remove first: a request is processed once. If its mail fails, the user can ask again right away (below).
            $this->db->query('DELETE FROM `' . PasswordReset::TABLE . '` WHERE `id` = ?', [$request['id']]);

            $login = trim(is_string($request['login']) ? $request['login'] : '');
            $key = mb_strtolower($login);
            if ($login === '' || isset($done[$key])) {
                continue;   // same nickname/address requested several times in this batch
            }
            $done[$key] = true;

            $where = str_contains($login, '@') ? '`mail_key` = ?' : "`nick` = ? AND `mail` <> ''";
            $accounts = $this->db->all(
                'SELECT `id`, `nick`, `mail`, `reset_expires` FROM `' . Auth::TABLE . "` WHERE {$where}",
                [$login],
            );
            foreach ($accounts as $account) {
                // A link was sent less than RESEND_AFTER ago: don't send another one
                $expires = $account['reset_expires'];
                if (is_numeric($expires) && (int) $expires - self::VALIDITY + self::RESEND_AFTER > now()->getTimestamp()) {
                    continue;
                }
                $id = (int) $account['id'];
                $nick = is_string($account['nick']) ? $account['nick'] : '';
                $mailAddress = is_string($account['mail']) ? $account['mail'] : '';

                $token = bin2hex(random_bytes(32));
                $hash = hash('sha256', $token);
                // Only while the account still has the exact bytewise address read above (including trailing
                // spaces): changing it in account settings ends reset links, and a link mailed to the old address
                // afterwards would undo that.
                $stored = $this->db->query(
                    'UPDATE `' . Auth::TABLE . '` SET `reset_hash` = ?, `reset_expires` = ? WHERE `id` = ? AND BINARY `mail` = BINARY ?',
                    [$hash, now()->getTimestamp() + self::VALIDITY, $id, $mailAddress],
                )->rowCount() === 1;
                if (!$stored) {
                    continue;
                }
                $text = "Hallo {$nick},\n\n"
                    . "für deinen Account auf {$this->siteUrl} wurde ein neues Passwort angefordert.\n"
                    . "Über diesen Link kannst du innerhalb der nächsten Stunde ein neues Passwort festlegen:\n\n"
                    . $this->siteUrl . ($this->path)($this->routeName, ['token' => $token]) . "\n\n"
                    . 'Der Link funktioniert nur einmal. Wenn du kein neues Passwort angefordert hast, kannst du diese Mail ignorieren – dein bisheriges Passwort bleibt gültig.';
                try {
                    $this->mail->send($mailAddress, "Neues Passwort für {$this->siteName}", $text);
                    $sent++;
                } catch (\Throwable $e) {
                    error_log("cron:password-resets: mail for user {$id} failed: " . $e->getMessage());
                    $failed++;
                    // Nobody got the link: remove it, so the RESEND_AFTER wait doesn't stop a new request (unless
                    // something replaced it meanwhile)
                    $this->db->query(
                        'UPDATE `' . Auth::TABLE . '` SET `reset_hash` = NULL, `reset_expires` = NULL WHERE `id` = ? AND `reset_hash` = ?',
                        [$id, $hash],
                    );
                }
            }
        }
        return ['requests' => count($requests), 'sent' => $sent, 'failed' => $failed];
    }
}
