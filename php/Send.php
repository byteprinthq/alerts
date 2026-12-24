<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Pterodactyl\Facades\Activity;
use Throwable;

/** Sends what is due at one place. Only ever in the queue. */
final class Send implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /** Seconds until the next try, longer every time. After the last one it failed. */
    public const array AGAIN = [60, 300, 900, 3600];

    /** Tries in a row without success after which a place is paused; a clear "no" counts as five. */
    public const int ENOUGH = 10;

    /** Seconds one job works at most; the rest is for the next one, so that others get their turn. */
    private const int WORK = 30;

    public int $tries = 1;

    public int $timeout = 55;

    public string $queue = 'standard';

    public mixed $delay = null;

    public function __construct(private readonly int $place) {}

    public static function soon(int $place, int $seconds = 0): void
    {
        $job = new self($place);
        $job->delay = $seconds > 0 ? $seconds : null;
        dispatch($job);
    }

    /** Whether wake() has anything to do. One query. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => Post::query()->where(fn ($query) => $query->whereIn('state', ['waiting', 'busy'])->orWhere('dirty', true))->exists(), false, false);
    }

    /** Every minute: places where something is due, and messages whose worker was stopped in the middle. */
    public static function wake(): void
    {
        // Nobody knows whether it arrived. Twice is worse than a word about it in the history.
        Post::query()->where('state', 'busy')->where('busy_at', '<', now()->subMinutes(5))->update(['state' => 'failed', 'note' => 'lost']);
        $now = now();
        $due = Post::query()->where('due_at', '<=', $now)->where('state', 'waiting')->distinct()->pluck('place_id')
            ->merge(Post::query()->where('dirty', true)->where('due_at', '<=', $now)->distinct()->pluck('place_id'));
        $due->unique()->each(fn (int $place) => self::soon($place));
    }

    public function handle(): void
    {
        gc_collect_cycles(); // What the jobs before left lying. PHP itself waits with that until the worker is nearly full.
        Limits::read();
        $lock = Cache::lock("alerts:send:$this->place", 60);
        if (! $lock->get()) {
            // The one that is at work looks for more before it ends; the look of the minute finds what it missed.
            return;
        }
        $until = microtime(true) + self::WORK;
        try {
            while (microtime(true) < $until && $this->next()) {
            }
        } finally {
            $lock->release();
        }
        $next = Post::query()->where('place_id', $this->place)->where('state', 'waiting')->min('due_at');
        if ($next !== null && ($wait = (int) ceil(now()->diffInSeconds(CarbonImmutable::parse($next)))) < 60) {
            self::soon($this->place, max(1, $wait));
        }
    }

    /** @return bool whether there may be more */
    private function next(): bool
    {
        $now = now()->toImmutable();
        $place = Place::query()->with(['user', 'server.subusers'])->find($this->place);
        if ($place === null) {
            return false;
        }
        $post = Post::query()->where('place_id', $place->id)->where('state', 'waiting')->where('due_at', '<=', $now)->orderByDesc('test')->orderBy('due_at')->orderBy('id')->first();
        if ($post === null) {
            return $this->edit($place, $now);
        }
        $stops = $place->stops($post->test ? null : $post->kind);
        if ($stops !== null && ! ($post->test && $stops === 'paused')) {
            $this->change($post, 'waiting', ['state' => 'dropped', 'note' => $stops]);

            return true;
        }
        if (! $post->test) {
            $quiet = $post->urgent ? null : $place->quietUntil($now);
            $free = $quiet === null ? $this->free($place, $now) : null;
            if ($quiet !== null || $free !== null) {
                $this->change($post, 'waiting', ['due_at' => $quiet ?? $free, 'note' => $quiet !== null ? 'quiet' : 'limit']);

                return true;
            }
        }
        // Whoever turns "waiting" into "busy" has it. Nobody else sends it.
        if (! $this->change($post, 'waiting', ['state' => 'busy', 'busy_at' => $now, 'tries' => $post->tries + 1])) {
            return true;
        }
        if (! Limits::take()) {
            $this->change($post, 'busy', $post->test ? ['state' => 'dropped', 'note' => 'panel', 'tries' => $post->tries] : ['state' => 'waiting', 'note' => 'panel', 'tries' => $post->tries, 'due_at' => $now->addSeconds(max(5, RateLimiter::availableIn('alerts:all')))]);

            return true;
        }
        $post->refresh();
        $answer = Carrier::take($place, $post);
        $this->after($place, $post, $answer);

        return true;
    }

    private function after(Place $place, Post $post, Answer $answer): void
    {
        $now = now()->toImmutable();
        if ($answer->good) {
            $this->change($post, 'busy', ['state' => 'sent', 'note' => null, 'code' => $answer->code, 'sent_at' => $now, 'remote' => $answer->remote === null ? null : encrypt($answer->remote, false)]);
            Place::query()->whereKey($place->id)->toBase()->update(['failures' => 0]);
            // A test that arrives ends a pause that failures began, not one a person made.
            $post->test && Place::query()->whereKey($place->id)->whereIn('note', ['failing', 'gone'])->toBase()->update(['paused_at' => null, 'note' => null]);

            return;
        }
        $wait = $post->test || $answer->final ? null : self::AGAIN[$post->tries - 1] ?? null;
        $this->change($post, 'busy', $wait === null
            ? ['state' => 'failed', 'note' => $answer->note, 'code' => $answer->code]
            : ['state' => 'waiting', 'note' => $answer->note, 'code' => $answer->code, 'due_at' => $now->addSeconds(max($wait, min($answer->wait, 3600)))]);
        // A test that fails says so to the person who pressed the button, and that is enough.
        if ($post->test || $answer->note === 'busy') {
            return;
        }
        $failures = $place->failures + ($answer->final ? 5 : 1);
        Place::query()->whereKey($place->id)->toBase()->update(['failures' => $failures]);
        $gone = $answer->note === 'gone' && ! $place->strange();
        if ($gone || $failures >= self::ENOUGH) {
            self::pause($place, $gone ? 'gone' : 'failing');
        }
    }

    /** A webhook that was deleted does not come back, and one that failed ten times needs a look by a person. */
    private static function pause(Place $place, string $why): void
    {
        if (Place::query()->whereKey($place->id)->whereNull('paused_at')->toBase()->update(['paused_at' => now(), 'note' => $why]) === 0) {
            return;
        }
        rescue(function () use ($place, $why): void {
            $log = Activity::event($place->server_id === null ? 'admin:alerts.paused' : 'server:alerts.paused')->property('name', $place->name);
            ($place->server === null ? $log : $log->subject($place->server))->log();
            if ($place->kind !== 'mail' && $place->user !== null) {
                Letter::paused($place, $why);
            }
        });
    }

    /** The count of a message that is already there. @return bool whether there may be more */
    private function edit(Place $place, CarbonImmutable $now): bool
    {
        $post = Post::query()->where('place_id', $place->id)->where('state', 'sent')->where('dirty', true)->where('due_at', '<=', $now)->orderBy('id')->first();
        if ($post === null || Post::query()->whereKey($post->id)->where('dirty', true)->toBase()->update(['dirty' => false]) === 0) {
            return $post !== null;
        }
        $post->refresh();
        if ($post->remote !== null && $place->stops($post->kind) === null && Limits::take()) {
            $answer = Carrier::change($place, $post);
            if (! $answer->good && ! $answer->final && $post->last_at->gt($now->subHour())) {
                Post::query()->whereKey($post->id)->toBase()->update(['dirty' => true, 'due_at' => $now->addSeconds(max(120, min($answer->wait, 3600)))]);
            }
        }

        return true;
    }

    /** When the next message may go out; null when it may now. */
    private function free(Place $place, CarbonImmutable $now): ?CarbonImmutable
    {
        $most = min($place->most, Limits::most());
        $sent = Post::query()->where('place_id', $place->id)->where('state', 'sent')->where('test', false)->where('sent_at', '>', $now->subHour())->latest('sent_at')->skip($most - 1)->value('sent_at');

        return $sent === null ? null : CarbonImmutable::parse($sent)->addHour()->addSecond();
    }

    /** @param array<string, mixed> $values */
    private function change(Post $post, string $from, array $values): bool
    {
        return Post::query()->whereKey($post->id)->where('state', $from)->toBase()->update($values) === 1;
    }

    public function failed(?Throwable $error): void
    {
        // The next look of the minute takes it up again. Nothing here may write an address into a log.
    }
}
