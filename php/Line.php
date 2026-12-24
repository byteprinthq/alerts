<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;

/** The words of a message, in the language and the time zone of its place. */
final class Line
{
    /** Servers named in one message. */
    private const int NAMED = 15;

    /** @return array{title: string, lines: list<string>, link: string} plain text; whoever sends it makes it safe for its place */
    public static function of(Post $post, Place $place): array
    {
        $say = fn (string $word, array $values = []): string => (string) trans("ext-alerts::said.$word", $values, $place->language);
        $count = fn (string $word, int $number, array $values = []): string => (string) trans_choice("ext-alerts::said.$word", $number, ['count' => $number] + $values, $place->language);
        $parts = array_values($post->parts);
        if ($post->test) {
            return ['title' => $say('test'), 'lines' => [$say('test_about', ['name' => self::tidy($parts[0]['name'])])], 'link' => url($parts[0]['link'])];
        }
        $word = ($post->good ? 'good.' : 'one.').$post->kind;
        $newest = max(array_column($parts, 'last'));
        $times = fn (array $part): string => $part['count'] > 1
            ? $count('times', $part['count'], ['from' => self::time($part['first'], $place, $newest), 'to' => self::time($part['last'], $place, $newest)])
            : self::time($part['last'], $place, $newest);
        if (count($parts) === 1) {
            $part = $parts[0];

            return ['title' => $say($word, ['name' => self::tidy($part['name'])]), 'lines' => [...self::details($part['values'], $post->good, $say, $count), $times($part)], 'link' => url($part['link'])];
        }
        $lines = array_map(fn (array $part): string => implode(', ', [self::tidy($part['name']), $times($part)]), array_slice($parts, 0, self::NAMED));
        if (count($parts) > self::NAMED) {
            $lines[] = $count('more', count($parts) - self::NAMED);
        }

        return ['title' => $say($post->good ? 'many_good' : 'many', ['what' => $say("name.$post->kind"), 'count' => count($parts)]), 'lines' => $lines, 'link' => url($place->server_id === null ? '/' : $parts[0]['link'])];
    }

    /** @param array<string, mixed> $values @return list<string> */
    private static function details(array $values, bool $good, callable $say, callable $count): array
    {
        $all = [];
        if (isset($values['percent'])) {
            $all[] = $say('percent', ['value' => $values['percent'], 'over' => $values['over']]);
        }
        if (isset($values['minutes'])) {
            $all[] = $count($good ? 'after' : 'minutes', (int) $values['minutes']);
        }
        if ($values['restarted'] ?? false) {
            $all[] = $say('restarted');
        }
        if (isset($values['files'])) {
            $all[] = $count('files', (int) $values['files']);
        }
        if (($values['names'] ?? []) !== []) {
            $all[] = implode(', ', array_map(self::tidy(...), $values['names']));
        }
        if (($values['who'] ?? []) !== []) {
            $all[] = $say('by', ['name' => implode(', ', array_map(self::tidy(...), $values['who']))]);
        }

        return $all;
    }

    /** "14:02", with the day when it was not the same day as now. */
    private static function time(int $at, Place $place, int $newest): string
    {
        $time = CarbonImmutable::createFromTimestamp($at, $place->zone)->locale(str_replace('-', '_', $place->language));

        return $time->isSameDay(CarbonImmutable::now($place->zone)) && $time->isSameDay(CarbonImmutable::createFromTimestamp($newest, $place->zone)) ? $time->format('H:i') : $time->translatedFormat('j M Y H:i');
    }

    /** One line, not too long, without signs that nobody sees or that turn the text around. */
    public static function tidy(string $name): string
    {
        $name = (string) preg_replace(['/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{115F}\x{1160}\x{3164}]+/u', '/\s+/u'], [' ', ' '], mb_scrub($name));

        return mb_strimwidth(trim($name), 0, 80, '…');
    }

    /** For Zrzur: no bold, no link, no mention and no command can come out of a name. */
    public static function chat(string $text): string
    {
        $text = (string) preg_replace('/([\\\\*_~`|<>\[\]#])/', '\\\\$1', $text);

        return str_replace(['@', '://'], ["@\u{200B}", ":\u{200B}//"], (string) preg_replace('/^(\s*)([-+]|\d+\.)(\s)/', '$1\\\\$2$3', $text));
    }
}
