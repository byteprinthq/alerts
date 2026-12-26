<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Node as PanelNode;
use Pterodactyl\Models\Server;

/**
 * Every minute: looks at the servers some alert waits for, and says what changed since the last look. One question to each node answers for all
 * of its servers, and only what changed is written.
 */
final class Look
{
    /** Seconds between two looks from which on nobody knows what happened in between. Then it begins anew instead of guessing. */
    private const int BLIND = 200;

    private const int AT_ONCE = 500;

    /** Whether any alert waits for something a node knows. One query, and no node is asked. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => Rule::query()->where('on', true)->whereIn('kind', [...Kinds::STATES, ...Kinds::MEASURES, 'node'])->whereHas('places')->exists(), false, false);
    }

    /** After $until no further node is asked, and nothing is concluded about those that were not. */
    public static function now(float $until = INF): void
    {
        $lock = Cache::lock('alerts:look', 110);
        if (! $lock->get()) {
            return;
        }
        try {
            $rules = Rule::query()->with('places')->where('on', true)->whereIn('kind', [...Kinds::STATES, ...Kinds::MEASURES, 'node'])->get()->filter(fn (Rule $rule): bool => $rule->places->isNotEmpty());
            if ($rules->isNotEmpty()) {
                self::all($rules, $until);
            }
        } finally {
            $lock->release();
        }
    }

    /** @param Collection<int, Rule> $rules */
    private static function all(Collection $rules, float $until): void
    {
        $watch = $rules->where('kind', '!=', 'node');
        $everything = $watch->contains('server_id', null);
        $columns = ['id', 'uuid', 'uuidShort', 'name', 'node_id', 'owner_id', 'egg_id', 'status', 'cpu', 'memory', 'disk'];
        $servers = $watch->isEmpty() ? new Collection : Server::query()->without(['allocation'])->with('transfer')->when(! $everything, fn ($query) => $query->whereIn('id', $watch->pluck('server_id')->unique()))->get($columns);
        $nodes = PanelNode::query()->when(! $rules->contains('kind', 'node'), fn ($query) => $query->whereIn('id', $servers->pluck('node_id')->unique()))->get()->keyBy('id');
        $asked = [];
        // Longest not heard of first.
        $seenAt = DB::table('alertx_nodes')->pluck('seen', 'node_id');
        $answers = Node::all($nodes->sortBy(fn (PanelNode $node): int => (int) ($seenAt[$node->id] ?? 0))->keyBy('id'), $until, $asked);
        $nodes = $nodes->only($asked);
        $time = time();
        $seen = DB::table('alertx_nodes')->get()->keyBy('node_id');
        $open = DB::table('alertx_open')->whereIn('rule_id', $rules->modelKeys())->get()->groupBy('rule_id')->map->keyBy('about');
        $byServer = $watch->whereNotNull('server_id')->groupBy('server_id');
        $forAll = $watch->whereNull('server_id');

        foreach ($servers->chunk(self::AT_ONCE) as $some) {
            $known = DB::table('alertx_servers')->whereIn('server_id', $some->modelKeys())->get()->keyBy('server_id');
            $write = [];
            foreach ($some as $server) {
                $server->setRelation('node', $nodes->get($server->node_id));
                $old = $known->get($server->id);
                $was = $old === null ? Change::NEW : ['out_said' => (bool) $old->out_said] + array_intersect_key((array) $old, Change::NEW);
                $before = $seen->get($server->node_id)?->seen;
                $before = $before !== null && $time - $before <= self::BLIND ? (int) $before : null;
                $now = $answers[$server->node_id][$server->uuid] ?? null;
                if ($now === null) {
                    continue;
                }
                if ($server->status !== null || $server->transfer !== null) {
                    // Suspended, installing or on the move: what it does now is nobody's news.
                    $is = Change::NEW;
                    $told = [];
                } else {
                    [$is, $told] = Change::of($was, $now, $time, $before,
                        fn (): bool => Node::goodbyes(new Collection([$server]))[$server->id] ?? false,
                        fn (int $from, int $to): bool => Wanted::off($server, CarbonImmutable::createFromTimestamp($from, config('app.timezone')), CarbonImmutable::createFromTimestamp($to, config('app.timezone'))));
                    $mine = $forAll->concat($byServer->get($server->id) ?? []);
                    rescue(fn () => self::one($server, $mine, $told, $is, $now, $open, $time));
                }
                if ($old === null || $is != $was) {
                    $write[] = ['server_id' => $server->id] + $is;
                }
            }
            if ($write !== []) {
                DB::table('alertx_servers')->upsert($write, ['server_id'], array_keys(Change::NEW));
            }
        }
        foreach ($nodes as $node) {
            rescue(fn () => self::node($node, isset($answers[$node->id]), $seen->get($node->id), $rules->where('kind', 'node'), $open, $time));
        }
        DB::table('alertx_nodes')->upsert(array_map(fn (int $id): array => ['node_id' => $id, 'seen' => $time, 'away' => null], array_keys($answers)), ['node_id'], ['seen', 'away']);
    }

    /**
     * @param Collection<int, Rule> $rules
     * @param list<array{string, int, array<string, mixed>}> $told
     * @param array<string, mixed> $is
     * @param array{state: string, uptime: int, cpu: float, memory: int, disk: int} $now
     * @param Collection<int, Collection<string, object>> $open
     */
    private static function one(Server $server, Collection $rules, array $told, array $is, array $now, Collection $open, int $time): void
    {
        $about = "s$server->id";
        foreach ($told as [$kind, $at, $values]) {
            $when = CarbonImmutable::createFromTimestamp($at, config('app.timezone'));
            $heard = [];
            if ($kind === 'back') {
                foreach ($rules->where('kind', 'crash')->where('again', true) as $rule) {
                    $heard = [...$heard, ...Tell::that('crash', $server, $values, "g:$rule->id:$about:$at", $when, new Collection([$rule]), true)];
                }
            }
            Tell::that($kind, $server, $values, "$kind:$about:$at", $when, $rules->where('kind', $kind)->values(), false, $heard);
        }
        foreach ($rules as $rule) {
            $row = $open->get($rule->id)?->get($about);
            if ($rule->kind === 'offline') {
                $since = $is['off_at'];
                // Only what went off after the alert was made: a server that is off for months is no news.
                if ($row === null && $since !== null && $since >= $rule->armed_at->getTimestamp() && $time - $since >= $rule->options['minutes'] * 60 - 5) {
                    self::open($rule, $about, ['since' => $since, 'active' => true, 'told' => $time, 'under' => null]);
                    Tell::that('offline', $server, ['minutes' => intdiv($time - $since + 30, 60)], "offline:$rule->id:$about:$since", null, new Collection([$rule]));
                } elseif ($row !== null && $since === null) {
                    self::open($rule, $about, null);
                    if ($rule->again) {
                        Tell::that('offline', $server, ['minutes' => intdiv($time - (int) $row->since + 30, 60)], "g:$rule->id:$about:$row->since", null, new Collection([$rule]), true);
                    }
                }
            } elseif (in_array($rule->kind, Kinds::MEASURES, true)) {
                $was = $row === null ? null : ['since' => $row->since, 'active' => (bool) $row->active, 'told' => $row->told, 'under' => $row->under];
                $percent = $now['state'] === 'offline' && $rule->kind !== 'disk' ? null : self::percent($rule->kind, $server, $now);
                [$new, $say] = Change::measure($was, $percent, $rule->options['over'], $rule->options['minutes'], $rule->options['gap'], $time);
                if ($new != $was) {
                    self::open($rule, $about, $new);
                }
                if ($say === 'over' || $say === 'good' && $rule->again) {
                    Tell::that($rule->kind, $server, ['percent' => (int) round((float) $percent), 'over' => $rule->options['over']], "$say:$rule->id:$about:$time", null, new Collection([$rule]), $say === 'good');
                }
            }
        }
    }

    /** @param Collection<int, Rule> $rules @param Collection<int, Collection<string, object>> $open */
    private static function node(PanelNode $node, bool $answers, ?object $seen, Collection $rules, Collection $open, int $time): void
    {
        $away = $answers ? null : ($seen?->away ?? $time);
        if (! $answers && $seen?->away === null) {
            DB::table('alertx_nodes')->upsert([['node_id' => $node->id, 'seen' => $seen?->seen, 'away' => $time]], ['node_id'], ['away']);
        }
        foreach ($rules as $rule) {
            $row = $open->get($rule->id)?->get("n$node->id");
            if ($row === null && $away !== null && ! $node->maintenance_mode && $time - $away >= $rule->options['minutes'] * 60 - 5) {
                self::open($rule, "n$node->id", ['since' => $away, 'active' => true, 'told' => $time, 'under' => null]);
                Tell::that('node', $node, ['minutes' => max(1, intdiv($time - $away + 30, 60))], "node:$rule->id:n$node->id:$away", null, new Collection([$rule]));
            } elseif ($row !== null && $answers) {
                self::open($rule, "n$node->id", null);
                if ($rule->again) {
                    Tell::that('node', $node, ['minutes' => max(1, intdiv($time - (int) $row->since + 30, 60))], "g:$rule->id:n$node->id:$row->since", null, new Collection([$rule]), true);
                }
            }
        }
    }

    /** Remembers what is not good at the moment, or forgets it. @param array<string, mixed>|null $row */
    public static function open(Rule $rule, string $about, ?array $row): void
    {
        $table = DB::table('alertx_open');
        $row === null ? $table->where('rule_id', $rule->id)->where('about', $about)->delete() : $table->upsert([['rule_id' => $rule->id, 'about' => $about] + $row], ['rule_id', 'about'], ['since', 'active', 'told', 'under']);
    }

    /** Of what the server may use; null when it has no limit. Of the processor without a limit, one core is 100. @param array{cpu: float, memory: int, disk: int} $now */
    public static function percent(string $kind, Server $server, array $now): ?float
    {
        return match ($kind) {
            'cpu' => $server->cpu > 0 ? $now['cpu'] / $server->cpu * 100 : $now['cpu'],
            'memory' => $server->memory > 0 ? $now['memory'] / ($server->memory * 1024 * 1024) * 100 : null,
            default => $server->disk > 0 ? $now['disk'] / ($server->disk * 1024 * 1024) * 100 : null,
        };
    }
}
