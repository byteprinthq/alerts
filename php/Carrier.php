<?php

declare(strict_types=1);

namespace Alerts;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Brings one message to its place. Addresses never leave this class, not in an answer and not in an error. */
final class Carrier
{
    /** Words for what came back, or for why nothing could be asked. */
    public const array ANSWERS = ['gone', 'missing', 'forbidden', 'refused', 'busy', 'trouble', 'moved', 'no_answer', 'slow', 'certificate', 'unknown', 'private', 'address'];

    private const int SECONDS = 10;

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

    public static function sign(string $key, string $time, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', "$time.$body", $key);
    }

    private static function to(string $url): \Illuminate\Http\Client\PendingRequest
    {
        // An answer is short. Taking less than what was offered makes curl hang up; an exception in "progress" would let it go on until the time is over.
        $kept = Utils::streamFor(fopen('php://temp', 'r+'));
        $sink = FnStream::decorate($kept, ['write' => static fn (string $part): int => $kept->getSize() + strlen($part) > self::MOST_BYTES ? 0 : $kept->write($part)]);

        return Outside::to($url, self::SECONDS)->acceptJson()->withOptions(['sink' => $sink]);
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
            $code === 429 => new Answer(false, 'busy', $code, wait: (int) ceil((float) $answer->header('Retry-After'))),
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

        return ['url' => strtok($url, '#'), 'host' => $host];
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
