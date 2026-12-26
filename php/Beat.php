<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Node as PanelNode;

/**
 * Tells uptime monitors that a server runs, once a minute. Nothing is said while it does not: the monitor then misses the call, which is how
 * push monitors work, and a panel that stands still is missed the same way. The panel has one worker for everything, so many are called at the
 * same time, and one that does not answer is left alone for a while, longer every time.
 */
final class Beat implements ShouldQueue
{
    use Dispatchable;

    /** Servers in one job. */
    private const int SOME = 50;

    /** Minutes a monitor that does not answer is left alone at most. */
    private const int REST = 5;

    public int $tries = 1;

    public int $timeout = 50;

    public string $queue = 'standard';

    private readonly int $at;

    /** @param list<int> $servers */
    public function __construct(private readonly array $servers)
    {
        $this->at = time();
    }

    /** Whether there is any address. One query. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => Monitor::query()->exists(), false, false);
    }

    /** One question to each node, then a job for every fifty servers that run. */
    /** After $until no further node is asked: what is left is looked at the next minute. */
    public static function all(float $until = INF): void
    {
        Monitor::query()->with('server')->chunkById(500, function ($monitors) use ($until): void {
            $servers = $monitors->pluck('server')->filter(fn ($server): bool => $server !== null && $server->status === null && $server->transfer === null && ! Cache::has("alerts:beat:rest:$server->id"));
            $answers = Node::all(PanelNode::query()->whereIn('id', $servers->pluck('node_id')->unique())->get()->keyBy('id'), $until);
            $run = $servers->filter(fn ($server): bool => ($answers[$server->node_id][$server->uuid]['state'] ?? null) === 'running')->pluck('id');
            foreach ($run->chunk(self::SOME) as $some) {
                dispatch(new self($some->values()->all()));
            }
        }, 'server_id');
    }

    public function handle(): void
    {
        // The queue stood still: the next minute has a job of its own, and what is said now has to be true now.
        if (time() - $this->at > 55) {
            return;
        }
        Limits::read();
        $monitors = Monitor::query()->with(['user', 'server.subusers'])->whereKey($this->servers)->get()->filter(fn (Monitor $monitor): bool => $monitor->stops() === null)->keyBy('server_id');
        foreach (Carrier::beats($monitors->map(fn (Monitor $monitor): string => $monitor->secret['url'])->all()) as $id => $answer) {
            // Only what was asked for: a new address that was saved meanwhile is not marked with the answer of the old one.
            Monitor::query()->whereKey($id)->where('secret', $monitors[$id]->getRawOriginal('secret'))->toBase()->update(['called_at' => now(), 'good' => $answer->good]);
            if ($answer->good) {
                Cache::forget("alerts:beat:failed:$id");

                continue;
            }
            $failed = 1 + (int) Cache::get("alerts:beat:failed:$id", 0);
            Cache::put("alerts:beat:failed:$id", $failed, 3600);
            // Twice in a row it is tried again at once: a call that got lost must not look like a server that is down.
            $failed < 3 || Cache::put("alerts:beat:rest:$id", true, 60 * min(self::REST, $failed - 1) - 5);
        }
    }
}
