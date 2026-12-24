<?php

declare(strict_types=1);

namespace Alerts;

/** What an alert can be about. */
final class Kinds
{
    /** Seen by looking at the nodes every minute. */
    public const array STATES = ['start', 'stop', 'crash', 'offline', 'back'];

    public const array MEASURES = ['memory', 'disk', 'cpu'];

    /** Said by the panel itself when it is over. */
    public const array RESULTS = ['installed', 'install_failed', 'backup_done', 'backup_failed'];

    /** Read from the activity log. */
    public const array ACTIVITY = [
        'helper_added' => ['server:subuser.create'],
        'helper_removed' => ['server:subuser.delete'],
        'files_deleted' => ['server:file.delete', 'server:sftp.delete'],
        'backup_deleted' => ['server:backup.delete'],
        'database_password' => ['server:database.rotate-password'],
        'password' => ['user:account.password-changed', 'auth:password-reset'],
    ];

    /** Kinds after which "it is good again" means something. */
    public const array AGAIN = ['crash', 'offline', 'memory', 'disk', 'cpu', 'install_failed', 'backup_failed', 'node'];

    /** @return list<string> */
    public static function all(bool $panel): array
    {
        return [...self::STATES, ...self::MEASURES, ...self::RESULTS, ...array_keys(self::ACTIVITY), ...($panel ? ['node'] : [])];
    }

    /** What a person has to be allowed to see in the panel before an alert may tell it to them. */
    public static function right(string $kind): ?string
    {
        return match ($kind) {
            'backup_done', 'backup_failed' => 'backup.read',
            'helper_added', 'helper_removed' => 'user.read',
            'files_deleted', 'backup_deleted', 'database_password', 'password' => 'activity.read',
            default => null,
        };
    }
}
