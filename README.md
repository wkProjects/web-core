# wkprojects/web-core

Shared PHP 8.5 web infrastructure for wkprojects applications (`wkqb-web`, `wkstats`).

## Included components

- **Database & Schema:** `Database` (lazy PDO/MariaDB wrapper in UTC), `DuplicateKeyException` (PII-safe error 1062 wrapper), `Migrations`, `SchemaDump`, `CronLog`
- **Authentication & Passwords:** `Password` (Argon2id hashing & length bounds), `Auth` (atomic `FOR UPDATE` lockout, timing-safe dummy verify, guarded rehash, `confirm()`), `PasswordReset`, `PasswordResetMailer` (advisory lock, exact email race guard, rollback on SMTP failure)
- **HTTP, Routing & Views:** `Session` (DB-backed Symfony sessions + CSRF tokens), `Http\Dispatcher` (Symfony Routing + login/CSRF guard), `Http\Controller` (request/response helpers), `View` (Twig + cache-busted `asset()` + `path()`), `Url` (`site()`, `safe()`), `Mail` (lazy Symfony Mailer)
- **Console Commands:** `Command\MigrateCommand`, `Command\CleanupSessionsCommand`, `Command\PasswordResetsCommand`

## Development

```bash
composer lint
composer analyse
composer cs
composer test
```

Database tests in `tests/Database` run automatically when `TEST_DB_HOST` is set (pointing at a MariaDB test database whose name ends with `_test`) and are skipped otherwise.
