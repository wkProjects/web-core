<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

use RuntimeException;

/**
 * Thrown when an account update or password change finds that the account was deleted, banned, or modified
 * concurrently (e.g. a password reset or another tab changed the password version or e-mail address), so
 * Database::transaction() rolls back any earlier writes in the same transaction.
 */
final class StaleAccountException extends RuntimeException
{
}
