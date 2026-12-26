<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\Node as PanelNode;
use Pterodactyl\Models\Server;
use Throwable;

/** Questions to the nodes. */
final class Node
{
    /** Nodes or servers asked at the same time. */
    private const int AT_ONCE = 10;

    /**
     * Every server of these nodes with one question to each node, however many servers it has.
     *
     * @param Collection<int, PanelNode> $nodes
     * @return array<int, array<string, array{state: string, uptime: int, cpu: float, memory: int, disk: int}>> by the id of the node and the uuid of the server; silent nodes are missing
     */
    public static function all(Collection $nodes, float $until = INF, array &$asked = []): array
    {
        $all = [];
        foreach (self::ask($nodes->mapWithKeys(fn (PanelNode $node): array => [$node->id => [$node, '/api/servers']])->all(), $until, $asked) as $id => $servers) {
            $all[$id] = [];
            foreach ($servers as $one) {
                // The rest of the answer, with the variables of the server, is left where it is.
                if (is_array($one) && is_string($one['configuration']['uuid'] ?? null)) {
                    $use = $one['utilization'] ?? [];
                    $all[$id][$one['configuration']['uuid']] = ['state' => (string) ($one['state'] ?? 'offline'), 'uptime' => (int) ($use['uptime'] ?? 0), 'cpu' => (float) ($use['cpu_absolute'] ?? 0), 'memory' => (int) ($use['memory_bytes'] ?? 0), 'disk' => (int) ($use['disk_bytes'] ?? 0)];
                }
            }
        }

        return $all;
    }

    /** Whether the last lines of these servers say that they were closed in order. @param Collection<int, Server> $servers @return array<int, bool> by the id of the server */
    public static function goodbyes(Collection $servers): array
    {
        $answers = self::ask($servers->mapWithKeys(fn (Server $server): array => [$server->id => [$server->node, "/api/servers/$server->uuid/logs?size=100"]])->all());

        return array_map(fn (array $answer): bool => self::goodbye(array_filter((array) ($answer['data'] ?? []), is_string(...))), $answers);
    }

    /** Games say so when they are closed in order. @param array<int, string> $lines */
    public static function goodbye(array $lines): bool
    {
        return preg_match('/\b(stopping (the )?server|server (is )?(shutting down|stopping|closed)|shutting down( the)? (server|proxy)|closing (the )?(server|listener))\b/i', implode("\n", array_slice($lines, -40))) === 1;
    }

    /** @param array<int, array{PanelNode, string}> $questions @return array<int, array<array-key, mixed>> */
    private static function ask(array $questions, float $until = INF, array &$asked = []): array
    {
        $answers = [];
        foreach (array_chunk($questions, self::AT_ONCE, true) as $some) {
            if (microtime(true) > $until) {
                break;
            }
            $asked = [...$asked, ...array_keys($some)];
            $got = Http::pool(function ($pool) use ($some): array {
                $all = [];
                foreach ($some as $id => [$node, $path]) {
                    /** @var PendingRequest $request */
                    $request = $pool->as((string) $id);
                    $all[] = $request->withToken($node->getDecryptedKey())->acceptJson()->timeout(8)->connectTimeout(3)->withOptions(['verify' => App::isProduction()])->get($node->getConnectionAddress().$path);
                }

                return $all;
            });
            foreach ($got as $id => $answer) {
                if ($answer instanceof Response && $answer->successful()) {
                    try {
                        $answers[(int) $id] = (array) $answer->json();
                    } catch (Throwable) {
                        // Not an answer; the next look is in a minute.
                    }
                }
            }
        }

        return $answers;
    }
}
