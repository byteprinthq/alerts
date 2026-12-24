<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as Rules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;

/** Something happened: who wants to hear it, and does it go into a message that is already there? Nothing is sent here. */
final class Tell
{
    /** A crash within this many seconds after the last one belongs to the same story, and so to the same message. */
    private const int LOOP = 1800;

    /** But no story is longer than this. */
    private const int STORY = 21_600;

    /** A mail cannot be changed later, so a crash waits this long for the next one before it is told, and at most HELD. */
    private const int HOLD = 180;

    private const int HELD = 600;

    /** Seconds between two changes of a message that is already there. */
    private const int EDIT = 60;

    /**
     * @param array<string, mixed> $values
     * @param string $mark names the moment; it is told once, however many workers see it
     * @param Collection<int, Rule>|null $rules only these; without them all that wait for this kind
     * @param list<int> $not places that heard it already
     * @return list<int> the places
     */
    public static function that(string $kind, Server|Node $about, array $values, string $mark, ?CarbonImmutable $at = null, ?Collection $rules = null, bool $good = false, array $not = []): array
    {
        $at ??= now()->toImmutable();
        $server = $about instanceof Server ? $about : null;
        $rules ??= Rule::query()->where('on', true)->where('kind', $kind)->where(fn ($query) => $query->whereNull('server_id')->when($server, fn ($query) => $query->orWhere('server_id', $server->id)))->get();
        // A server the extension Plans closed tells its own places nothing; the alerts of the panel's owner go on.
        $closed = $server !== null && ! Allowed::open($server);
        $rules = $rules->filter(fn (Rule $rule): bool => $rule->armed_at->lte($at->addSecond()) && ! ($closed && $rule->server_id !== null))->values();
        if ($rules->isEmpty()) {
            return [];
        }
        (new Rules($rules->all()))->loadMissing('places');
        // Who has the bot say it already is not told a second time in their private places.
        if ($server !== null && ! $good && $server->user !== null && Bots::says($kind, $server, $server->user)) {
            $not = [...$not, ...$rules->flatMap(fn (Rule $rule) => $rule->places->filter(fn (Place $place): bool => $place->bot() && $place->user_id === $server->owner_id)->modelKeys())->all()];
        }
        $part = ['name' => $about->name, 'link' => $server ? "/server/$server->uuidShort" : "/panel/nodes/$about->id", 'count' => 1, 'first' => $at->getTimestamp(), 'last' => $at->getTimestamp(), 'values' => $values];

        $told = DB::transaction(function () use ($kind, $about, $server, $mark, $at, $rules, $good, $not, $part): ?array {
            if (DB::table('alertx_events')->insertOrIgnore(['mark' => mb_substr($mark, 0, 120), 'at' => now()]) === 0) {
                return null;
            }
            $told = [];
            foreach ($rules as $rule) {
                foreach ($rule->places as $place) {
                    if (! in_array($place->id, $told, true) && ! in_array($place->id, $not, true)) {
                        $told[] = $place->id;
                        self::add($place, $kind, $good, $rules->contains(fn (Rule $one): bool => $one->urgent && $one->places->contains('id', $place->id)), ($server ? 's' : 'n').$about->id, $part, $at);
                    }
                }
            }
            DB::afterCommit(static fn () => array_map(Send::soon(...), $told));

            return $told;
        }, 3);
        if ($told !== null && $server !== null && ! $good && ! $closed) {
            self::owner($kind, $server, $rules);
        }

        return $told ?? [];
    }

    /** What the owner of a server hears privately through Zrzur Bot, if they want to (zrzur.json). */
    private const array OWNERS = ['crash', 'offline', 'memory', 'disk', 'install_failed'];

    /** Not again about the same server and thing for this many seconds. */
    private const int QUIET = 1800;

    /** @param Collection<int, Rule> $rules */
    private static function owner(string $kind, Server $server, Collection $rules): void
    {
        $owner = $server->user;
        // Whoever has a private place for this hears it there.
        if (! in_array($kind, self::OWNERS, true) || $owner === null || ! Bots::present() || Bots::says($kind, $server, $owner)
            || $rules->contains(fn (Rule $rule): bool => $rule->places->contains(fn (Place $place): bool => $place->bot() && $place->user_id === $owner->id))
            || ! Cache::add("alerts:owner:$server->id:$kind", true, self::QUIET)) {
            return;
        }
        rescue(fn () => Zrzur::person($owner, $kind, ['server' => $server->name], url("/server/$server->uuidShort")));
    }

    /** @param array{name: string, link: string, count: int, first: int, last: int, values: array<string, mixed>} $part */
    private static function add(Place $place, string $kind, bool $good, bool $urgent, string $key, array $part, CarbonImmutable $at): void
    {
        // One after the other for each place, so that two things at once end in one message.
        Place::query()->whereKey($place->id)->lockForUpdate()->first();
        $now = now()->toImmutable();
        $same = fn () => Post::query()->where('place_id', $place->id)->where('kind', $kind)->where('good', $good)->where('test', false);
        $crash = $kind === 'crash' && ! $good;
        $waits = $crash && ! $place->edits();

        $post = $same()->where('state', 'waiting')->lockForUpdate()->first();
        if ($post !== null) {
            self::merge($post, $key, $part, $at);
            $post->urgent = $post->urgent || $urgent;
            if ($waits && $post->tries === 0) {
                $post->due_at = $post->due_at->max($now->addSeconds(self::HOLD))->min($post->first_at->addSeconds(self::HELD)->max($now));
            }
            $post->save();

            return;
        }
        if ($crash) {
            $post = $same()->whereIn('state', ['busy', 'sent'])->where('last_at', '>=', $at->subSeconds(self::LOOP))->where('first_at', '>=', $at->subSeconds(self::STORY))->latest('id')->lockForUpdate()->get()
                ->first(fn (Post $post): bool => isset($post->parts[$key]));
            if ($post !== null) {
                self::merge($post, $key, $part, $at);
                if ($place->edits()) {
                    $post->dirty = true;
                    $post->due_at = $now->max(($post->sent_at ?? $now)->addSeconds(self::EDIT));
                }
                $post->save();

                return;
            }
        }
        $last = $place->together > 0 ? $same()->where('state', 'sent')->where('sent_at', '>', $now->subMinutes($place->together))->max('sent_at') : null;
        $due = $last === null ? $now : CarbonImmutable::parse($last)->addMinutes($place->together);
        Post::query()->create([
            'place_id' => $place->id, 'server_id' => $place->server_id, 'owner_id' => $place->owner_id, 'kind' => $kind, 'good' => $good, 'urgent' => $urgent, 'parts' => [$key => $part],
            'due_at' => $waits ? $due->max($now->addSeconds(self::HOLD)) : $due, 'first_at' => $at, 'last_at' => $at,
        ]);
    }

    /** @param array{name: string, link: string, count: int, first: int, last: int, values: array<string, mixed>} $part */
    private static function merge(Post $post, string $key, array $part, CarbonImmutable $at): void
    {
        $parts = $post->parts;
        $old = $parts[$key] ?? null;
        $parts[$key] = $old === null ? $part : ['count' => $old['count'] + 1, 'first' => min($old['first'], $part['first']), 'last' => max($old['last'], $part['last']), 'values' => self::both($old['values'], $part['values'])] + $part;
        $post->parts = $parts;
        $post->first_at = $post->first_at->min($at);
        $post->last_at = $post->last_at->max($at);
    }

    /** The newest values; of files and people the names of all, but not endlessly many. @param array<string, mixed> $old @param array<string, mixed> $new @return array<string, mixed> */
    private static function both(array $old, array $new): array
    {
        foreach (['names', 'who'] as $list) {
            if (isset($old[$list]) || isset($new[$list])) {
                $new[$list] = array_slice(array_values(array_unique([...($old[$list] ?? []), ...($new[$list] ?? [])])), 0, 5);
            }
        }
        if (isset($old['files'])) {
            $new['files'] = $old['files'] + ($new['files'] ?? 0);
        }

        return $new;
    }
}
