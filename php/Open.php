<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** What is wrong with a server at this moment, as far as its own alerts watch it. Said above its console. */
final class Open
{
    /** @return list<array{kind: string, since: int|null}>|null null: this person has nothing to see here */
    public static function of(User $user, Server $server): ?array
    {
        if (! $user->can('ext.alerts.view', $server) || ! Allowed::open($server)) {
            return null;
        }
        $rules = Rule::query()->where('server_id', $server->id)->where('on', true)->get(['id', 'kind'])
            ->filter(fn (Rule $rule): bool => Kinds::right($rule->kind) === null || $user->can(Kinds::right($rule->kind), $server));
        if ($rules->isEmpty()) {
            return [];
        }
        $kinds = $rules->pluck('kind', 'id');
        $all = [];
        foreach (DB::table('alertx_open')->whereIn('rule_id', $kinds->keys())->where('active', true)->where('about', "s$server->id")->get(['rule_id', 'since']) as $row) {
            $kind = (string) $kinds[$row->rule_id];
            $all[$kind] = ['kind' => $kind, 'since' => $row->since === null ? null : (int) $row->since];
        }
        // A crash is not a row of one alert: it is what was seen of the server.
        if ($kinds->contains('crash')) {
            $seen = DB::table('alertx_servers')->where('server_id', $server->id)->where('bad', 'crash')->first(['bad_at']);
            if ($seen !== null) {
                $all['crash'] = ['kind' => 'crash', 'since' => $seen->bad_at === null ? null : (int) $seen->bad_at];
            }
        }

        return array_values($all);
    }
}
