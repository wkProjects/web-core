# wkprojects/web-core

Shared web infrastructure (PHP 8.5 or newer) for wkprojects applications (`wkqb-web`, `wkstats`).

## Included components

- **Database & Schema:** `Database` (lazy PDO/MariaDB wrapper in UTC), `DuplicateKeyException` (PII-safe error 1062 wrapper), `Migrations` (advisory-locked runner with open-transaction rollback guard), `SchemaDump`, `CronLog`
- **Accounts, Authentication & Passwords:** `Password` (Argon2id hashing & length bounds), `Users` (nickname normalization/validation, uniqueness checks, row-locked updates & password version rotation), `StaleAccountException`, `Auth` (atomic `FOR UPDATE` lockout, post-verify state recheck, timing-safe dummy verify, guarded rehash, `confirm()`, `currentUser()`), `PasswordReset` (single-update reset with `password_version` bump), `PasswordResetMailer` (advisory lock, `mail_key` lookup, `BINARY` email race guard, rollback on SMTP failure)
- **HTTP, Routing & Views:** `Session` (DB-backed Symfony sessions with mandatory rotation, `user_id`, `password_version`, `refreshPasswordVersion()` + tab-safe CSRF tokens), `Http\Dispatcher` (Symfony Routing + login/CSRF guard), `Http\Controller` (request/response helpers), `View` (Twig + cache-busted `asset()` + `path()`), `Url` (`site()`, `safe()`), `Mail` (lazy Symfony Mailer)
- **Console Commands:** `Command\MigrateCommand`, `Command\CleanupSessionsCommand`, `Command\PasswordResetsCommand`

## Canonical account schema (v2)

`Auth`, `Users`, `PasswordReset` and `PasswordResetMailer` operate on the unified `users` and `reset_requests` tables (applications may append extra columns on `users`, such as UI preferences):

```sql
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nick` varchar(20) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_version` int(10) unsigned NOT NULL DEFAULT 0,
  `mail` varchar(100) NOT NULL,
  `mail_key` varchar(100) GENERATED ALWAYS AS (nullif(`mail`,'')) VIRTUAL
    COMMENT 'mail, NULL without address: unique, but any number of accounts may have none',
  `banned` tinyint(1) NOT NULL DEFAULT 0,
  `registered_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_login` timestamp NULL DEFAULT NULL,
  `reset_hash` char(64) DEFAULT NULL,
  `reset_expires` int(11) DEFAULT NULL,
  `login_failures` int(11) NOT NULL DEFAULT 0,
  `login_locked_until` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nick` (`nick`),
  UNIQUE KEY `mail` (`mail_key`),
  KEY `idx_reset_hash` (`reset_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `reset_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `login` varchar(100) NOT NULL,
  `requested_at` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

## v2 Usage Examples

### Registration & initial session login

`Session::login()` requires an explicit `$passwordVersion` (`0` for newly created accounts) and throws `RuntimeException` if session ID rotation fails:

```php
try {
    $userId = $db->transaction(function (Database $db) use ($users, $nick, $password, $mail): int {
        $userId = $users->create($nick, $password, $mail);
        // perform any associated domain writes in the same transaction
        return $userId;
    });
} catch (DuplicateKeyException $e) {
    if (!in_array($e->key, [Users::KEY_NICK, Users::KEY_MAIL], true)) {
        throw $e;
    }
    // Show the error for the duplicate field.
    return;
}
$session->login($userId, 0, ['last_news' => 0]);
```

### Loading the authenticated user

`Auth::currentUser()` returns `array{id: int, nick: string}|null` by default, or includes requested extra columns (such as `style`) while logging out deleted, banned, or stale-version sessions:

```php
// wkqb:
$user = $this->session === null ? null : $this->auth()->currentUser($this->session);

// wkstats (explicitly type extra columns at the application boundary):
$row = $this->session === null ? null : $this->auth()->currentUser($this->session, extraColumns: ['style']);
$user = $row === null ? null : [
    'id' => $row['id'],
    'nick' => $row['nick'],
    'style' => is_numeric($row['style'] ?? null) ? (int) $row['style'] : 0,
];
```

### Account & password updates

Call `Auth::confirm()` **before** opening the transaction because it manages its own lockout transaction. Run `Users::updateAccount()`, optional `Users::changePassword()` and domain updates in one transaction. Catch exceptions **outside** the transaction and call `$session->refreshPasswordVersion()` only after commit.

Every password change, including a manual database update, must increment `password_version` in the same statement. Rehashing the same password at login leaves the version unchanged.

```php
$current = $db->one('SELECT `mail` FROM `users` WHERE `id` = ?', [$userId]);
if (!$auth->confirm($userId, $currentPassword)) {
    // Show the password error. The attempt already counts towards lockout.
    return;
}

$expectedMail = (string) ($current['mail'] ?? '');
$version = $session->passwordVersion();

try {
    $db->transaction(function (Database $db) use ($users, $userId, $newMail, $expectedMail, $version, $newNick, $newPassword): void {
        $users->updateAccount($userId, $newMail, $expectedMail, $version, $newNick);
        if ($newPassword !== null) {
            $users->changePassword($userId, $newPassword, $version);
        }
        // any associated domain updates in the same transaction
    });
} catch (StaleAccountException) {
    $session->logout();
    // Redirect to sign in again.
    return;
} catch (DuplicateKeyException $e) {
    if (!in_array($e->key, [Users::KEY_NICK, Users::KEY_MAIL], true)) {
        throw $e;
    }
    // Show the error for the duplicate field.
    return;
}

if ($newPassword !== null) {
    $session->refreshPasswordVersion($version + 1);
}
```

## Development

```bash
composer validate
composer lint
composer analyse
composer cs
composer test
```

Database tests in `tests/Database` run automatically when `TEST_DB_HOST` is set (pointing at a MariaDB test database whose name ends with `_test`) and are skipped otherwise.
