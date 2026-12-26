<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner of the panel allows. */
final class Limits
{
    public const array PLACES = ['zrzur', 'web', 'mail', 'telegram', 'ntfy', 'slack'];

    /** Read anew in every request and every job: a worker lives for hours and would keep what it read first. */
    private static ?ExtensionSettings $settings = null;

    public static function read(): void
    {
        self::$settings = new ExtensionSettings('alerts');
    }

    public static function rules(): int
    {
        return self::number('rules', 30);
    }

    public static function places(): int
    {
        return self::number('places', 10);
    }

    /** Places of one server: the setting, or what the server's plan allows when that is less. null: the page of the owner of the panel. */
    public static function placesOf(?Server $server): int
    {
        return $server === null ? self::places() : min(self::places(), (int) Allowed::limit($server, 'places', 50));
    }

    /** @return list<string> where new alerts of this server may go */
    public static function kindsOf(?Server $server): array
    {
        return $server === null ? self::kinds() : array_values(array_intersect(self::kinds(), (array) Allowed::limit($server, 'kinds', self::PLACES)));
    }

    /** Messages to one place in an hour. */
    public static function most(): int
    {
        return self::number('most', 30);
    }

    /** Everything this panel sends in an hour, tests and changed counts too. */
    public static function all(): int
    {
        return self::number('all', 1000);
    }

    /** @return bool whether one more may go out now; then it is counted */
    public static function take(): bool
    {
        // Counted first and taken back, so that two workers never both get the last one.
        if (RateLimiter::hit('alerts:all', 3600) <= self::all()) {
            return true;
        }
        RateLimiter::decrement('alerts:all', 3600);

        return false;
    }

    public static function full(): bool
    {
        return RateLimiter::tooManyAttempts('alerts:all', self::all());
    }

    /** @return list<int> of addresses people type */
    public static function ports(): array
    {
        $chosen = self::value('ports');

        return array_values(array_unique([443, ...array_map(intval(...), is_array($chosen) ? $chosen : [])]));
    }

    public static function days(): int
    {
        return self::number('days', 30);
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        $chosen = self::value('kinds');

        return array_values(array_intersect(self::PLACES, is_array($chosen) ? $chosen : self::PLACES));
    }

    /** @return array<string, mixed> */
    public static function shown(?Server $server = null): array
    {
        return ['rules' => self::rules(), 'places' => self::placesOf($server), 'most' => self::most(), 'days' => self::days(), 'kinds' => self::kindsOf($server)];
    }

    private static function number(string $name, int $usual): int
    {
        return max(1, (int) (self::value($name) ?? $usual));
    }

    private static function value(string $name): mixed
    {
        return (self::$settings ??= new ExtensionSettings('alerts'))->get($name);
    }
}
