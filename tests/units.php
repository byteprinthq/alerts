<?php

// The parts that calculate, without a panel's data: docker exec <panel> php /tmp/alertx-src/tests/units.php
declare(strict_types=1);

use Alerts\Carrier;
use Alerts\Change;
use Alerts\Line;
use Alerts\Node;
use Alerts\Outside;
use Alerts\Panel;
use Alerts\Place;
use Alerts\Post;
use Carbon\CarbonImmutable;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// The files next to this one, not the ones that are installed.
spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'Alerts\\') && is_file($file = __DIR__.'/../php/'.substr($class, 7).'.php')) {
        require $file;
    }
}, prepend: true);
$app->make('translator')->addNamespace('ext-alerts', __DIR__.'/../resources/lang');

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
    }
};

// A server, looked at once a minute: [state, uptime in seconds, wanted?, goodbye?]. What is told, by minute.
$film = function (array $looks): array {
    $seen = Change::NEW;
    $told = [];
    $time = 1_800_000_000;
    foreach ($looks as $minute => $look) {
        [$state, $up] = $look;
        [$seen, $now] = Change::of($seen, ['state' => $state, 'uptime' => $up * 1000], $time, $minute === 0 ? null : ($look[4] ?? false ? null : $time - 60), fn (): bool => $look[3] ?? false, fn (): bool => $look[2] ?? false);
        foreach ($now as [$kind, , $values]) {
            $told[] = "$minute $kind".($values['restarted'] ?? false ? ' again' : '').(isset($values['minutes']) ? " {$values['minutes']}" : '');
        }
        $time += 60;
    }

    return $told;
};
$up = fn (int $from, int $count): array => array_map(fn (int $i): array => ['running', $from + $i * 60], range(0, $count - 1));
$off = fn (int $count): array => array_fill(0, $count, ['offline', 0]);
$is('nothing happens', [], $film($up(500, 10)));
$is('first look tells nothing', [], $film($off(20)));
$is('started', ['1 start'], $film([['offline', 0], ['running', 30], ['running', 90]]));
$is('stopped by a person', ['1 stop'], $film([['running', 500], ['offline', 0, true], ...$off(3)]));
$is('stopped, the word comes late', ['2 stop'], $film([['running', 500], ['offline', 0], ['offline', 0, true], ...$off(3)]));
$is('stopped in order from the console', ['1 stop'], $film([['running', 500], ['offline', 0, false, true], ...$off(3)]));
$is('seen while it was stopping', ['2 stop'], $film([['running', 500], ['stopping', 560], ['offline', 0], ...$off(3)]));
$is('crashed and stays off', ['3 crash'], $film([['running', 500], ...$off(6)]));
$is('crashed and comes back by itself', ['3 crash', '6 back 1'], $film([['running', 500], ...$up(10, 8)]));
$is('restarted by a person', ['1 start again'], $film([['running', 500], ['running', 20, true], ['running', 80]]));
$is('a crash loop is a crash each time, never a start', ['2 crash', '3 crash', '4 crash', '6 crash', '9 back 3'], $film([['running', 500], ['running', 10], ['running', 15], ['running', 5], ['running', 12], ['running', 72], ['running', 132], ['running', 192], ['running', 252], ['running', 312]]));
$is('back after a long time', ['1 stop', '15 start', '15 back 14'], $film([['running', 500], ['offline', 0, true], ...$off(13), ['running', 20]]));
$is('nobody looked for a while', [], $film([['running', 500], ['offline', 0, false, false, true], ...$off(3)]));
$is('off since before the first look, then on', ['19 start'], $film([...$off(19), ['running', 20], ['running', 80]]));
$first = Change::NEW;
foreach ([0, 60, 120] as $after) {
    [$first] = Change::of($first, ['state' => 'offline', 'uptime' => 0], 1_800_000_000 + $after, $after ? 1_800_000_000 + $after - 60 : null, fn (): bool => false, fn (): bool => false);
}
$is('off since nobody knows when', null, $first['off_at']);
$is('still starting', ['3 start'], $film([['offline', 0], ['starting', 20], ['starting', 80], ['running', 140]]));

// A value over a limit: the percent of each minute.
$load = function (array $values, int $minutes = 3, int $gap = 10): array {
    $open = null;
    $told = [];
    foreach ($values as $minute => $percent) {
        [$open, $say] = Change::measure($open, $percent, 90, $minutes, $gap, 1_800_000_000 + $minute * 60);
        $say === null || $told[] = "$minute $say";
    }

    return $told;
};
$is('short peaks', [], $load([95, 95, 50, 95, 95, 50]));
$is('over for three minutes', ['3 over'], $load([95, 95, 95, 95, 95]));
$is('again after the pause', ['3 over', '13 over'], $load(array_fill(0, 20, 95)));
$is('good again after two quiet minutes', ['3 over', '6 good'], $load([95, 95, 95, 95, 50, 50, 50, 50]));
$is('a dip is not good again', ['3 over'], $load([95, 95, 95, 95, 50, 95, 95, 95]));
$is('not told again inside the pause', ['3 over', '6 good'], $load([95, 95, 95, 95, 50, 50, 50, 95, 95, 95, 95, 95]));
$is('unknown is not over', [], $load([95, 95, null, 95, 95]));

$place = new Place(['zone' => 'Europe/Vienna', 'quiet' => ['from' => '23:00', 'to' => '07:00'], 'language' => 'en', 'kind' => 'zrzur', 'server_id' => 1]);
$quiet = fn (string $utc): ?string => $place->quietUntil(CarbonImmutable::parse($utc, 'UTC'))?->format('Y-m-d H:i');
$is('day', null, $quiet('2026-12-23 12:00'));
$is('before midnight', '2026-12-24 06:00', $quiet('2026-12-23 22:30'));
$is('after midnight', '2026-12-24 06:00', $quiet('2026-12-24 03:00'));
$is('the last minute', '2026-12-24 06:00', $quiet('2026-12-24 05:59'));
$is('over', null, $quiet('2026-12-24 06:00'));
$is('the night the clock goes forward', '2026-03-29 05:00', $quiet('2026-03-28 23:30'));
$place->quiet = ['from' => '13:00', 'to' => '15:00'];
$is('in the afternoon', '2026-12-23 14:00', $quiet('2026-12-23 12:30'));
$place->quiet = null;
$is('none', null, $quiet('2026-12-23 23:30'));

$long = str_repeat('aB3_-', 14);
$url = fn (string $kind, string $url): ?string => Carrier::address($kind, $url)['url'] ?? null;
$is('zrzur thread', "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long?thread_id=01HZZZZZZZZZZZZZZZZZZZ0002", $url('zrzur', "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long?wait=false&thread_id=01HZZZZZZZZZZZZZZZZZZZ0002"));
foreach (["http://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long", "https://a:b@api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long", "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long/../../users", 'https://api.zrzur.com/'] as $bad) {
    $is("not zrzur $bad", null, $url('zrzur', $bad));
}
$is('zrzur', "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long", $url('zrzur', "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$long"));
$is('not zrzur', null, $url('zrzur', "https://api.zrzur.com/webhooks/short/zrzur_wh_$long"));
foreach (['http://example.net/', 'https://user:pass@example.net/', 'ftp://example.net', 'example.net', "https://example.net/\r\nHost: x", 'https://', ''] as $bad) {
    $is('not an address '.json_encode($bad), null, $url('web', $bad));
}
foreach (['127.0.0.1', '10.0.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:7f00:1::'] as $address) {
    $is("private $address", false, Outside::isPublic($address));
}
$is('public', true, Outside::isPublic('1.1.1.1'));
$is('signature', 'sha256='.hash_hmac('sha256', '1800000000.{"a":1}', 'key'), Carrier::sign('key', '1800000000', '{"a":1}'));

$is('nobody is called', "@\u{200B}everyone \\<@\u{200B}123\\> \\*\\*x\\*\\* \\[a\\](https:\u{200B}//evil.net)", Line::chat('@everyone <@123> **x** [a](https://evil.net)'));
$is('no headline', '\\# x', Line::chat('# x'));
$is('no list', '1\\. x' === Line::chat('1. x') || '\\1. x' === Line::chat('1. x'), true);
$is('one line', 'Survival crashed. fake', Line::tidy("Survival\n\ncrashed.\r\u{202E}\u{200B} fake"));
$is('not endless', 80, mb_strwidth(Line::tidy(str_repeat('x', 500))));
$is('broken letters', true, mb_check_encoding(Line::tidy("abc\xff\xfe"), 'UTF-8'));

$is('closed in order', true, Node::goodbye(['[12:00:00] [Server thread/INFO]: Stopping the server']));
$is('not closed in order', false, Node::goodbye(['[12:00:00] java.lang.OutOfMemoryError: Java heap space']));
$is('files', ['files' => 4, 'names' => ['world/a', 'world/b', 'world/c']], Panel::values('files_deleted', ['directory' => '/world', 'files' => ['a', 'b', 'c', 'd']]));
$is('files over SFTP', ['files' => 1, 'names' => ['plugins/x.jar']], Panel::values('files_deleted', ['files' => ['/plugins/x.jar']]));

$post = fn (array $parts, string $kind = 'crash', bool $good = false): Post => new Post(['kind' => $kind, 'good' => $good, 'parts' => $parts]);
$today = CarbonImmutable::now('Europe/Vienna')->setTime(0, 1)->getTimestamp();
$part = fn (string $name, int $count, array $values = []): array => ['name' => $name, 'link' => '/server/abc', 'count' => $count, 'first' => $today, 'last' => $today + 60, 'values' => $values];
$is('one', ['title' => 'Survival crashed.', 'lines' => ['00:02'], 'link' => url('/server/abc')], Line::of($post(['s1' => $part('Survival', 1)]), $place));
$is('a loop', ['7 times from 00:01 to 00:02'], Line::of($post(['s1' => $part('Survival', 7)]), $place)['lines']);
$place->server_id = null;
$is('several', ['title' => 'Crashed (2)', 'lines' => ['Survival, 3 times from 00:01 to 00:02', 'Lobby, 00:02'], 'link' => url('/')], Line::of($post(['s1' => $part('Survival', 3), 's2' => $part('Lobby', 1)]), $place));
$is('many', 16, count(Line::of($post(array_map(fn (int $i): array => $part("Server $i", 1), range(1, 40))), $place)['lines']));
// Every kind has its words in every language, and every number its form.
foreach (Alerts\Shape::LANGUAGES as $language) {
    $place->language = $language;
    foreach (Alerts\Kinds::all(true) as $kind) {
        foreach (in_array($kind, Alerts\Kinds::AGAIN, true) ? [false, true] : [false] as $good) {
            foreach ([1, 2, 3, 5, 11, 21, 100] as $n) {
                $line = Line::of($post(['s1' => $part('Survival', $n, ['minutes' => $n, 'files' => $n, 'percent' => 95, 'over' => 90, 'restarted' => true, 'names' => ['x'], 'who' => ['mira']])], $kind, $good), $place);
                $all = $line['title'].implode(' ', $line['lines']);
                $is("words $language $kind", false, str_contains($all, 'ext-alerts') || str_contains($all, '|') || preg_match('/:(name|count|from|to|value|over)\b/', $all) === 1);
            }
        }
    }
}
$say = function (string $language, int $n) use ($place, $post, $part): string {
    $place->language = $language;

    return Line::of($post(['s1' => $part('X', 1, ['minutes' => $n])], 'offline'), $place)['lines'][0];
};
$is('russian', ['Длительность: 1 минута.', 'Длительность: 3 минуты.', 'Длительность: 5 минут.', 'Длительность: 21 минута.'], [$say('ru', 1), $say('ru', 3), $say('ru', 5), $say('ru', 21)]);
$is('arabic', ['لمدة دقيقة واحدة.', 'لمدة دقيقتين.', 'لمدة 5 دقائق.', 'لمدة 11 دقيقة.'], [$say('ar', 1), $say('ar', 2), $say('ar', 5), $say('ar', 11)]);

$back = Line::of(new Post(['kind' => 'offline', 'good' => true, 'parts' => ['s1' => ['name' => 'Survival', 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => ['minutes' => 3]]]]), new Place(['language' => 'en', 'zone' => 'UTC']));
$is('online again', ['Survival is online again.', 'After 3 minutes.'], [$back['title'], $back['lines'][0]]);

echo $wrong ? "$wrong of $asked wrong\n" : "All $asked right\n";
exit($wrong ? 1 : 0);
