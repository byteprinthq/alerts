<?php

declare(strict_types=1);

namespace Alerts;

use RuntimeException;

/** What people send is brought into shape, or refused with a word the page has a sentence for. */
final class Shape
{
    public const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];

    /** @param array<string, mixed> $in @return array<string, mixed> without address and key */
    public static function place(array $in): array
    {
        $name = Line::tidy(is_string($in['name'] ?? null) ? $in['name'] : '');
        throw_if($name === '' || mb_strlen($name) > 60, new Refused('name'));
        $language = $in['language'] ?? 'en';
        throw_unless(in_array($language, self::LANGUAGES, true), new Refused('language'));
        $zone = $in['zone'] ?? 'UTC';
        throw_unless(is_string($zone) && in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true), new Refused('zone'));
        $quiet = $in['quiet'] ?? null;
        if ($quiet !== null) {
            $quiet = is_array($quiet) ? ['from' => $quiet['from'] ?? null, 'to' => $quiet['to'] ?? null] : [];
            throw_unless(self::clock($quiet['from'] ?? null) && self::clock($quiet['to'] ?? null) && $quiet['from'] !== $quiet['to'], new Refused('quiet'));
        }

        return ['name' => $name, 'language' => $language, 'zone' => $zone, 'quiet' => $quiet, 'together' => self::number($in['together'] ?? 5, 0, 60, 'together'), 'most' => self::number($in['most'] ?? min(20, Limits::most()), 1, Limits::most(), 'most')];
    }

    /**
     * Complete, of the right kind, and not in a private network.
     *
     * @param array<string, mixed> $in what else was typed: the token and the chat
     * @return array{url: string, host: string, chat?: string, topic?: string, token?: string}
     */
    public static function address(string $kind, mixed $url, array $in = []): array
    {
        if ($kind === 'telegram') {
            $found = Carrier::telegram($in['token'] ?? null, $in['chat'] ?? null);
            throw_if(is_string($found), new Refused(is_string($found) ? $found : 'other'));
        } else {
            $found = is_string($url) ? Carrier::address($kind, $url) : null;
            throw_if($found === null, new Refused(is_string($url) ? Carrier::lacks($kind, $url) : "address_$kind"));
            if ($kind === 'ntfy' && ($token = $in['token'] ?? null) !== null && $token !== '') {
                throw_unless(is_string($token) && preg_match('/^[\x21-\x7e]{1,200}$/D', trim($token)) === 1, new Refused('token_ntfy'));
                $found['token'] = trim($token);
            }
        }
        try {
            Outside::to($found['url']);
        } catch (RuntimeException $error) {
            throw match ($error->getMessage()) {
                'private', 'unknown' => new Refused($error->getMessage()),
                'port' => new Refused('port', 422, ['ports' => implode(', ', Limits::ports())]),
                default => new Refused("address_$kind"),
            };
        }

        return $found;
    }

    /** @param array<string, mixed> $in @return array{kind: string, options: array<string, int>, again: bool, urgent: bool} */
    public static function rule(array $in, bool $panel): array
    {
        $kind = $in['kind'] ?? null;
        throw_unless(is_string($kind) && in_array($kind, Kinds::all($panel), true), new Refused('kind'));
        $given = is_array($in['options'] ?? null) ? $in['options'] : [];
        $options = [];
        if (in_array($kind, ['offline', 'node', ...Kinds::MEASURES], true)) {
            $options['minutes'] = self::number($given['minutes'] ?? ($kind === 'offline' ? 10 : 5), 1, 1440, 'minutes');
        }
        if (in_array($kind, Kinds::MEASURES, true)) {
            $options['over'] = self::number($given['over'] ?? 90, 1, $kind === 'cpu' ? 3200 : 100, 'over');
            $options['gap'] = self::number($given['gap'] ?? 60, 5, 10_080, 'gap');
        }

        return ['kind' => $kind, 'options' => $options, 'again' => ($in['again'] ?? false) === true && in_array($kind, Kinds::AGAIN, true), 'urgent' => ($in['urgent'] ?? false) === true];
    }

    private static function clock(mixed $time): bool
    {
        return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) === 1;
    }

    private static function number(mixed $value, int $least, int $most, string $word): int
    {
        throw_unless(is_int($value) && $value >= $least && $value <= $most, new Refused($word, 422, ['least' => $least, 'most' => $most]));

        return $value;
    }
}
