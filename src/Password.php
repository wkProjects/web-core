<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

/** Password rules and hashing. */
final class Password
{
    /** Applies whenever a password is set (registration, account page, reset); existing shorter passwords still work for login. */
    public const int MIN_LENGTH = 8;
    /** Upper bound in bytes to prevent Argon2id CPU/memory DoS on multi-megabyte inputs. */
    public const int MAX_LENGTH = 1024;

    public const array ARGON_PARAMS = [
        'memory_cost' => 16384,
        'time_cost' => 6,
        'threads' => 4,
    ];

    /** What is wrong with a new password and its confirmation, or null if it can be used. */
    public static function problem(string $password, string $confirmation): ?string
    {
        return match (true) {
            $password !== $confirmation => 'Die beiden Passwörter sind nicht identisch.',
            mb_strlen($password) < self::MIN_LENGTH => 'Das Passwort muss mindestens ' . self::MIN_LENGTH . ' Zeichen lang sein.',
            strlen($password) > self::MAX_LENGTH => 'Das Passwort darf höchstens ' . self::MAX_LENGTH . ' Zeichen lang sein.',
            default => null,
        };
    }

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, self::ARGON_PARAMS);
    }

    /** Was the hash made with other parameters (or an older algorithm)? Then hash the password again at login. */
    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, self::ARGON_PARAMS);
    }
}
