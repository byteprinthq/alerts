<?php

declare(strict_types=1);

namespace Alerts;

/**
 * What happened to a server between two looks. Only calculates, so that it can be tried without a node.
 *
 * What is remembered of a server: state; started, when it came on; off_at, since when it is off; out_at, when it was seen to have gone off
 * and nobody knows yet whether somebody wanted that; out_from, when it was last seen before; out_said, it was closed in order; on_at, it came
 * on and nobody was told yet; bad and bad_at, it crashed or was away, and nobody was told that it is back.
 *
 * @phpstan-type Seen array{state: string|null, started: int|null, off_at: int|null, out_at: int|null, out_from: int|null, out_said: bool, on_at: int|null, bad: string|null, bad_at: int|null}
 */
final class Change
{
    public const array NEW = ['state' => null, 'started' => null, 'off_at' => null, 'out_at' => null, 'out_from' => null, 'out_said' => false, 'on_at' => null, 'bad' => null, 'bad_at' => null];

    /** Seconds until the word of a stop button in the browser has come from the node, which sends it once a minute. */
    private const int NEWS = 80;

    /** Off for this long counts as "away", so that the next start is a return. */
    public const int AWAY = 600;

    /** A server that crashed is back when it has run this long. */
    public const int STEADY = 300;

    /**
     * @param Seen $seen
     * @param array{state: string, uptime: int} $now uptime in milliseconds
     * @param int|null $before when the node was last asked; null when that is so long ago that nobody knows what happened since
     * @param callable(): bool $goodbye does the console say that it was closed in order?
     * @param callable(int, int): bool $wanted did somebody switch it off between these times?
     * @return array{Seen, list<array{string, int, array<string, mixed>}>} what to remember, and what happened: kind, time, values
     */
    public static function of(array $seen, array $now, int $time, ?int $before, callable $goodbye, callable $wanted): array
    {
        $told = [];
        $is = in_array($now['state'], ['running', 'starting'], true);
        $was = in_array($seen['state'], ['running', 'starting'], true);
        $started = $is && $now['uptime'] > 0 ? $time - intdiv($now['uptime'], 1000) : ($is ? $seen['started'] : null);
        if ($seen['state'] === null || $before === null) {
            // Nobody looked for a while. What happened then is not guessed.
            $off = $is ? null : ($was ? $time : $seen['off_at']);

            return [['state' => $now['state'], 'started' => $started, 'off_at' => $off, 'bad' => $is ? null : $seen['bad'], 'bad_at' => $is ? null : $seen['bad_at']] + self::NEW, []];
        }
        // On at both looks, but it began anew in between. The clocks of node and panel may differ a little.
        $anew = $was && $is && $seen['started'] !== null && $started !== null && $started > $seen['started'] + 20;
        $out = $anew || $was && $now['state'] === 'offline' || $seen['state'] === 'stopping' && $now['state'] !== 'stopping';
        if ($out && $seen['out_at'] !== null) {
            // Off again before the last time was clear: nobody closes a server twice in a minute.
            $told[] = ['crash', $seen['out_at'], []];
            $seen = ['bad' => 'crash', 'bad_at' => $seen['bad_at'] ?? $seen['out_at'], 'out_at' => null, 'on_at' => null] + $seen;
        }
        if ($out) {
            $seen = ['out_at' => $time, 'out_from' => $before, 'out_said' => $seen['state'] === 'stopping' || $now['state'] === 'offline' && $goodbye()] + $seen;
        }
        if ($now['state'] === 'offline' && $seen['state'] !== 'offline') {
            // One that was off at the first look has been off for who knows how long.
            $seen['off_at'] ??= $time;
        }
        if ($now['state'] === 'running' && ($anew || $seen['state'] !== 'running')) {
            $seen['on_at'] = $time;
        }
        $again = false;
        if ($seen['out_at'] !== null) {
            if ($seen['out_said'] || $wanted((int) $seen['out_from'], $seen['out_at'])) {
                $again = $is || $now['state'] === 'stopping';
                // A restart is one thing, not two.
                $again || $told[] = ['stop', $seen['out_at'], []];
                $seen['out_at'] = null;
            } elseif ($time - $seen['out_at'] >= self::NEWS) {
                $told[] = ['crash', $seen['out_at'], []];
                $seen = ['bad' => 'crash', 'bad_at' => $seen['bad_at'] ?? $seen['out_at'], 'out_at' => null, 'on_at' => null] + $seen;
            }
        }
        $since = $seen['off_at'];
        if ($since !== null && $time - $since >= self::AWAY && $seen['bad'] === null) {
            $seen = ['bad' => 'away', 'bad_at' => $since] + $seen;
        }
        if ($seen['on_at'] !== null && $seen['out_at'] === null) {
            $told[] = ['start', $seen['on_at'], $again ? ['restarted' => true] : []];
            $seen['on_at'] = null;
        }
        if ($seen['bad'] !== null && $now['state'] === 'running' && $seen['out_at'] === null && ($seen['bad'] === 'away' || $started !== null && $time - $started >= self::STEADY)) {
            $told[] = ['back', $time, ['minutes' => max(1, (int) round((($seen['bad'] === 'crash' ? (int) $started : $time) - (int) $seen['bad_at']) / 60))]];
            $seen = ['bad' => null, 'bad_at' => null] + $seen;
        }
        if ($is) {
            $seen['off_at'] = null;
        }

        return [['state' => $now['state'], 'started' => $started] + $seen, $told];
    }

    /**
     * A value that is over a limit for some minutes. Once told, it is told again only after the pause.
     *
     * @param array{since: int|null, active: bool, told: int|null, under: int|null}|null $open
     * @param float|null $percent null: not known, or there is no limit
     * @return array{array{since: int|null, active: bool, told: int|null, under: int|null}|null, 'over'|'good'|null}
     */
    public static function measure(?array $open, ?float $percent, int $over, int $minutes, int $gap, int $time): array
    {
        $quiet = fn (?array $open): ?array => $open === null || $open['told'] === null || $time - $open['told'] >= $gap * 60 ? null : ['since' => null, 'active' => false, 'told' => $open['told'], 'under' => null];
        if ($percent === null) {
            return [$quiet($open), null];
        }
        if ($percent < $over) {
            if (! ($open['active'] ?? false)) {
                return [$quiet($open), null];
            }
            $open['under'] ??= $time;

            // Good again is only said when it stays good for two minutes.
            return $time - $open['under'] >= 115 ? [$quiet($open), 'good'] : [$open, null];
        }
        $open ??= ['since' => null, 'active' => false, 'told' => null, 'under' => null];
        $open = ['since' => $open['since'] ?? $time, 'under' => null] + $open;
        if ($time - $open['since'] >= $minutes * 60 - 5 && ($open['told'] === null || $time - $open['told'] >= $gap * 60)) {
            return [['active' => true, 'told' => $time] + $open, 'over'];
        }

        return [$open, null];
    }
}
