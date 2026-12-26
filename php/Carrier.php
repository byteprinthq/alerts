<?php

declare(strict_types=1);

namespace Alerts;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Brings one message to its place. Addresses never leave this class, not in an answer and not in an error. */
final class Carrier
{
    /** Words for what came back, or for why nothing could be asked. */
    public const array ANSWERS = ['gone', 'missing', 'forbidden', 'refused', 'busy', 'trouble', 'moved', 'no_answer', 'slow', 'certificate', 'unknown', 'private', 'address'];

    private const int SECONDS = 10;

    /** A monitor only has to take a short call. */
    private const int BEAT_SECONDS = 5;

    /** Monitors called at the same time. */
    private const int AT_ONCE = 25;

    private const int MOST_BYTES = 65_536;

    private const string ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public static function take(Place $place, Post $post): Answer
    {
        if ($place->bot()) {
            $line = Line::of($post, $place);
            // True: the bot brings it, or the person wants nothing of this. False: not connected, or the mail is wanted: then as a mail.
            if (Zrzur::person($place->user, 'message', ['title' => $line['title'], 'details' => implode(', ', $line['lines'])], $line['link'])) {
                return new Answer(true);
            }
        }
        if ($place->personal()) {
            try {
                $place->user->notifyNow(Letter::about($place, $post));

                return new Answer(true);
            } catch (Throwable) {
                return new Answer(false, 'mail');
            }
        }
        if ($place->kind === 'web') {
            return self::web($place, $post);
        }
        if (in_array($place->kind, ['telegram', 'ntfy', 'slack'], true)) {
            return self::other($place, $post);
        }
        $url = $place->secret['url'];

        return self::ask(fn (): Response => self::to($url)->withQueryParameters(self::query($url) + ['wait' => 'true'])->post(strtok($url, '?'), self::chat($place, $post)), 'gone');
    }

    /** The same message with the count of now. */
    public static function change(Place $place, Post $post): Answer
    {
        $url = $place->secret['url'];

        return self::ask(fn (): Response => self::to($url)->withQueryParameters(self::query($url))->patch(strtok($url, '?')."/messages/$post->remote", self::chat($place, $post)), 'refused');
    }

    /** @return array{content: string, allowed_mentions: array{parse: list<string>}, flags?: int} */
    private static function chat(Place $place, Post $post): array
    {
        $line = Line::of($post, $place);
        $clean = Line::chat(...);
        $text = '**'.$clean($line['title']).'**';
        foreach ($line['lines'] as $one) {
            $text .= "\n".$clean($one);
        }

        // Nobody is called by a message of ours, whatever a server or a file is named.
        return ['content' => Str::limit($text, 1800, '…')."\n<{$line['link']}>", 'allowed_mentions' => ['parse' => []]];
    }

    private static function web(Place $place, Post $post): Answer
    {
        $line = Line::of($post, $place);
        $body = (string) json_encode([
            'id' => $post->id, 'event' => $post->test ? 'test' : $post->kind, 'good_again' => $post->good, 'text' => $line['title'], 'details' => $line['lines'], 'link' => $line['link'], 'panel' => url('/'),
            'about' => array_values(array_map(fn (string $key, array $part): array => [
                'type' => $key[0] === 'n' ? 'node' : 'server', 'name' => $part['name'], 'link' => url($part['link']), 'count' => $part['count'],
                'first_at' => gmdate('Y-m-d\TH:i:s\Z', $part['first']), 'last_at' => gmdate('Y-m-d\TH:i:s\Z', $part['last']), 'values' => (object) $part['values'],
            ], array_keys($post->parts), $post->parts)),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $time = (string) time();
        $url = $place->secret['url'];

        return self::ask(fn (): Response => self::to($url)->withHeaders(['X-Alerts-Id' => (string) $post->id, 'X-Alerts-Time' => $time, 'X-Alerts-Signature' => self::sign($place->secret['key'], $time, $body)])->withBody($body, 'application/json')->post($url), null);
    }

    /** Telegram, ntfy and whatever takes messages the way Slack does. Plain words only: no name of a server or a file becomes a link, bold or a call. */
    private static function other(Place $place, Post $post): Answer
    {
        $line = Line::of($post, $place);
        $quiet = static fn (string $text): string => str_replace('@', "@\u{200B}", $text);
        $title = $quiet($line['title']);
        $lines = array_map($quiet, $line['lines']);
        $url = $place->secret['url'];
        $token = $place->secret['token'] ?? null;
        $body = match ($place->kind) {
            'telegram' => ['chat_id' => $place->secret['chat'], 'text' => Str::limit(implode("\n", [$title, ...$lines, $line['link']]), 3500, '…'), 'link_preview_options' => ['is_disabled' => true]],
            'ntfy' => ['topic' => $place->secret['topic'], 'title' => Str::limit($title, 200, '…'), 'message' => Str::limit(implode("\n", $lines === [] ? [$title] : $lines), 3000, '…'), 'click' => $line['link'], 'priority' => $post->urgent && ! $post->good ? 4 : 3],
            default => ['text' => Str::limit(implode("\n", array_map(static fn (string $one): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $one), [$title, ...$lines])), 3000, '…')."\n<{$line['link']}>"],
        };

        return self::ask(fn (): Response => ($token === null ? self::to($url) : self::to($url)->withToken($token))->post($url, $body), 'gone');
    }

    /**
     * Calls the push addresses of uptime monitors, as they were given, many at the same time.
     *
     * @param array<int, string> $urls
     * @return array<int, Answer>
     */
    public static function beats(array $urls): array
    {
        $all = [];
        foreach (array_chunk($urls, self::AT_ONCE, true) as $some) {
            $answers = Http::pool(function (Pool $pool) use ($some, &$all): void {
                foreach ($some as $id => $url) {
                    try {
                        self::to($url, self::BEAT_SECONDS, $pool->as((string) $id))->get($url);
                    } catch (RuntimeException $error) {
                        // Refused before anything was asked: a private address, or a name nobody knows.
                        $all[$id] = self::ask(static fn () => throw $error, 'gone');
                    }
                }
            });
            foreach ($answers as $id => $answer) {
                $all[$id] ??= self::ask(static fn (): Response => $answer instanceof Response ? $answer : throw $answer, 'gone');
            }
        }

        return $all;
    }

    public static function sign(string $key, string $time, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', "$time.$body", $key);
    }

    private static function to(string $url, int $seconds = self::SECONDS, ?PendingRequest $request = null): PendingRequest
    {
        // An answer is short. Taking less than what was offered makes curl hang up; an exception in "progress" would let it go on until the time is over.
        $kept = Utils::streamFor(fopen('php://temp', 'r+'));
        $sink = FnStream::decorate($kept, ['write' => static fn (string $part): int => $kept->getSize() + strlen($part) > self::MOST_BYTES ? 0 : $kept->write($part)]);

        return Outside::to($url, $seconds, $request)->acceptJson()->withOptions(['sink' => $sink]);
    }

    /** @param callable(): Response $request @param string|null $missing the word for "there is no such thing" */
    private static function ask(callable $request, ?string $missing): Answer
    {
        try {
            $answer = $request();
        } catch (ConnectionException $error) {
            return new Answer(false, preg_match('/cURL error (35|51|58|60|77|83)\b/', $error->getMessage()) === 1 ? 'certificate' : (str_contains($error->getMessage(), 'cURL error 28') ? 'slow' : 'no_answer'));
        } catch (RuntimeException $error) {
            return match ($error->getMessage()) {
                'private', 'address', 'port' => new Answer(false, $error->getMessage(), final: true),
                'unknown' => new Answer(false, 'unknown'),
                default => new Answer(false, 'no_answer'),
            };
        } catch (Throwable) {
            return new Answer(false, 'no_answer');
        }
        $code = $answer->status();
        $id = $missing === null ? null : $answer->json('_id');

        return match (true) {
            $answer->successful() => new Answer(true, null, $code, remote: is_string($id) && preg_match('/^'.self::ULID.'$/', $id) === 1 ? $id : null),
            $code === 429 => new Answer(false, 'busy', $code, wait: (int) ceil((float) ($answer->header('Retry-After') ?: $answer->json('parameters.retry_after')))),
            $code >= 500 || in_array($code, [408, 425], true) => new Answer(false, 'trouble', $code),
            $code >= 300 && $code < 400 => new Answer(false, 'moved', $code, true),
            in_array($code, [404, 410], true) => new Answer(false, $missing ?? 'missing', $code, true),
            in_array($code, [401, 403], true) => new Answer(false, 'forbidden', $code, true),
            default => new Answer(false, 'refused', $code, true),
        };
    }

    /**
     * An address as it is kept, or null when it is not one of this kind.
     *
     * @return array{url: string, host: string}|null
     */
    public static function address(string $kind, string $url): ?array
    {
        $url = trim($url);
        if (strlen($url) > 1000 || preg_match('/[\x00-\x20\x7f"<>\\\\^`{|}]/', $url) === 1 || ($parts = parse_url($url)) === false || strtolower($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $thread = preg_match('/^(?:.*&)?thread_id=('.self::ULID.')(?:&|$)/', $parts['query'] ?? '', $found) === 1 ? "?thread_id=$found[1]" : '';
        $path = $parts['path'] ?? '/';
        if ($kind === 'zrzur') {
            // A Zrzur of one's own is an address like any other, so it needs the owner's yes to any address.
            return ($host === 'api.zrzur.com' && ! isset($parts['port']) || in_array('web', Limits::kinds(), true)) && preg_match('#^((?:/[\w.-]+)*/webhooks/'.self::ULID.'/[\w-]{20,200})/?$#', $path, $found) === 1
                ? ['url' => "https://$host".(isset($parts['port']) ? ":{$parts['port']}" : '')."$found[1]$thread", 'host' => $host] : null;
        }

        // A server of one's own is an address like any other, so it needs the owner's yes to any address.
        $own = in_array('web', Limits::kinds(), true);
        if ($kind === 'slack') {
            return $own || $host === 'hooks.slack.com' && ! isset($parts['port']) && preg_match('#^/services/[\w/-]{10,200}$#', $path) === 1 ? ['url' => strtok($url, '#'), 'host' => $host] : null;
        }
        if ($kind === 'ntfy') {
            // The address of a topic. Messages go to the server itself, with the topic in them, so that every language arrives whole.
            if (isset($parts['query']) || preg_match('#^((?:/[\w.-]+)*)/([A-Za-z0-9_-]{1,64})/?$#', $path, $found) !== 1 || ! $own && ($host !== 'ntfy.sh' || isset($parts['port']) || $found[1] !== '')) {
                return null;
            }

            return ['url' => "https://$host".(isset($parts['port']) ? ":{$parts['port']}" : '').$found[1].'/', 'host' => $host, 'topic' => $found[2]];
        }

        return ['url' => strtok($url, '#'), 'host' => $host];
    }

    /**
     * A bot of Telegram and the chat it writes to.
     *
     * @return array{url: string, host: string, chat: string}|string the word for what is wrong
     */
    public static function telegram(mixed $token, mixed $chat): array|string
    {
        if (! is_string($token) || preg_match('/^\d{3,20}:[A-Za-z0-9_-]{30,100}$/D', $token = trim($token)) !== 1) {
            return 'token_telegram';
        }
        if (! is_string($chat) || preg_match('/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/D', $chat = trim($chat)) !== 1) {
            return 'chat_telegram';
        }

        return ['url' => "https://api.telegram.org/bot$token/sendMessage", 'host' => 'api.telegram.org', 'chat' => $chat];
    }

    /** Which part of an address is missing, as the word for its sentence. */
    public static function lacks(string $kind, string $url): string
    {
        $url = trim($url);
        if (preg_match('#^[a-z][a-z\d+.-]*:#i', $url) !== 1 && preg_match('#^(//)?[\w-]+(\.[\w-]+)+(/|$)#', $url) === 1) {
            return 'start';
        }
        $rest = [
            'zrzur' => '#^https://api\.zrzur\.com(?:/(?:webhooks(?:/([^?]*))?)?)?$#i',
        ][$kind] ?? null;
        if ($rest === null || preg_match($rest, strtok($url, '?#') ?: '', $found) !== 1) {
            return "address_$kind";
        }
        return preg_match('#^'.self::ULID.'(/|$)#', $found[1] ?? '') === 1 || strlen($found[1] ?? '') < 27 ? "cut_$kind" : "number_$kind";
    }

    /** @return array<string, string> */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $all);

        return array_filter($all, is_string(...));
    }
}
