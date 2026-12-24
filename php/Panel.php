<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;

/** What the panel itself knows: installations, backups and its activity log. */
final class Panel
{
    /** Entries looked at once more, because a slow request may write a smaller number later than a quick one a bigger. */
    private const int OVERLAP = 100;

    private const int MOST = 2000;

    public static function operation(OperationCompleted $event): void
    {
        $kinds = match ($event->operation) {
            'install', 'reinstall' => ['installed', 'install_failed'],
            'backup' => ['backup_done', 'backup_failed'],
            default => null,
        };
        $server = $kinds === null ? null : Server::query()->where('uuid', $event->serverUuid)->first();
        if ($server === null) {
            return;
        }
        [$done, $failed] = $kinds;
        $about = "s$server->id";
        // The same server may be installed often, and the panel gives no number to it.
        $mark = $event->operation === 'backup' ? $event->resourceUuid : $about.':'.intdiv(time(), 5);
        $values = $event->operation === 'backup' ? ['names' => array_filter([Backup::query()->where('uuid', $event->resourceUuid)->value('name')])] : [];
        if (! $event->successful) {
            $rules = self::waiting($failed, $server);
            Tell::that($failed, $server, $values, "$failed:$mark", null, $rules);
            foreach ($rules->where('again', true) as $rule) {
                Look::open($rule, $about, ['since' => time(), 'active' => true, 'told' => time(), 'under' => null]);
            }

            return;
        }
        $heard = [];
        foreach (self::waiting($failed, $server)->where('again', true) as $rule) {
            if (DB::table('alertx_open')->where('rule_id', $rule->id)->where('about', $about)->delete() > 0) {
                $heard = [...$heard, ...Tell::that($failed, $server, $values, "g:$rule->id:$mark", null, new Collection([$rule]), true)];
            }
        }
        Tell::that($done, $server, $values, "$done:$mark", null, null, false, $heard);
    }

    /** Whether any alert listens to the activity log. One query. */
    public static function waits(): bool
    {
        return rescue(fn (): bool => Rule::query()->where('on', true)->whereIn('kind', array_keys(Kinds::ACTIVITY))->exists(), false, false);
    }

    /** Every minute: the new entries of the activity log. What comes by SFTP is written there past every event, so the table itself is read. */
    public static function read(): void
    {
        $rules = Rule::query()->with('places')->where('on', true)->whereIn('kind', array_keys(Kinds::ACTIVITY))->get();
        $newest = (int) DB::table('activity_logs')->max('id');
        $mark = DB::table('alertx_marks')->where('name', 'activity')->value('value');
        // Nothing is read while no alert listens. What is older than the oldest of them is passed over, not worked through.
        if ($rules->isNotEmpty() && ($mark === null || $newest - $mark > self::MOST)) {
            $mark = max((int) $mark, (int) DB::table('activity_logs')->where('timestamp', '<', $rules->min('armed_at'))->max('id'));
        }
        if ($rules->isNotEmpty()) {
            $events = $rules->pluck('kind')->unique()->flatMap(fn (string $kind): array => Kinds::ACTIVITY[$kind])->all();
            $found = DB::table('activity_logs')->where('id', '>', max(0, $mark - self::OVERLAP))->where('id', '<=', $newest)->orderBy('id')->limit(self::MOST)->get(['id', 'event', 'actor_type', 'actor_id', 'properties', 'timestamp']);
            if ($found->count() === self::MOST) {
                $newest = (int) $found->last()->id;
            }
            // Filtered here: the few entries of a minute are found by their number, not by the index of all events of all times.
            $found = $found->whereIn('event', $events);
            if ($found->isNotEmpty()) {
                self::entries($found, $rules);
            }
        }
        DB::table('alertx_marks')->upsert([['name' => 'activity', 'value' => $newest]], ['name'], ['value']);
    }

    /** @param Collection<int, object> $found @param Collection<int, Rule> $rules */
    private static function entries(Collection $found, Collection $rules): void
    {
        $server = (new Server)->getMorphClass();
        $person = (new User)->getMorphClass();
        $subjects = DB::table('activity_log_subjects')->whereIn('activity_log_id', $found->pluck('id'))->whereIn('subject_type', [$server, $person])->get()->groupBy('activity_log_id');
        $actors = User::query()->whereIn('id', $found->where('actor_type', $person)->pluck('actor_id')->unique())->pluck('username', 'id');
        foreach ($found as $entry) {
            rescue(function () use ($entry, $subjects, $actors, $server, $person, $rules): void {
                $kind = array_find_key(Kinds::ACTIVITY, fn (array $events): bool => in_array($entry->event, $events, true));
                $mine = $subjects->get($entry->id) ?? new Collection;
                $actor = $entry->actor_type === $person ? $actors->get($entry->actor_id) : null;
                $at = CarbonImmutable::parse($entry->timestamp, config('app.timezone'));
                if ($kind === 'password') {
                    self::password((int) ($mine->firstWhere('subject_type', $person)?->subject_id ?? $entry->actor_id), $entry->id, $at, $rules);

                    return;
                }
                $about = Server::query()->find($mine->firstWhere('subject_type', $server)?->subject_id);
                if ($about !== null) {
                    Tell::that($kind, $about, self::values($kind, (array) json_decode($entry->properties, true)) + ($actor === null ? [] : ['who' => [$actor]]), "a:$entry->id", $at, self::for($rules, $kind, $about));
                }
            });
        }
    }

    /** Of the person's own servers and those they help with. @param Collection<int, Rule> $rules */
    private static function password(int $person, int $entry, CarbonImmutable $at, Collection $rules): void
    {
        $name = User::query()->whereKey($person)->value('username');
        if ($name === null) {
            return;
        }
        $rules = $rules->where('kind', 'password');
        $servers = Server::query()->where(fn ($query) => $query->where('owner_id', $person)->orWhereIn('id', Subuser::query()->where('user_id', $person)->select('server_id')))
            ->when(! $rules->contains('server_id', null), fn ($query) => $query->whereIn('id', $rules->pluck('server_id')))->limit(50)->get();
        foreach ($servers as $server) {
            Tell::that('password', $server, ['names' => [$name]], "a:$entry:$server->id", $at, self::for($rules, 'password', $server));
        }
    }

    /** What is told about an entry. An email address of a person is not: only their name here. @param array<string, mixed> $in @return array<string, mixed> */
    public static function values(string $kind, array $in): array
    {
        if ($kind === 'files_deleted') {
            $files = array_values(array_filter(array_map(fn (mixed $file): mixed => is_array($file) ? ($file['name'] ?? $file['file'] ?? null) : $file, (array) ($in['files'] ?? [])), is_string(...)));
            $folder = is_string($in['directory'] ?? null) ? trim($in['directory'], '/') : '';

            return ['files' => count($files), 'names' => array_map(fn (string $file): string => ltrim("$folder/".ltrim($file, '/'), '/'), array_slice($files, 0, 3))];
        }
        if (in_array($kind, ['helper_added', 'helper_removed'], true)) {
            return ['names' => array_filter([is_string($in['email'] ?? null) ? User::query()->where('email', $in['email'])->value('username') : null])];
        }

        return ['names' => array_filter([is_string($in['name'] ?? null) ? $in['name'] : null])];
    }

    /** @param Collection<int, Rule> $rules @return Collection<int, Rule> */
    private static function for(Collection $rules, string $kind, Server $server): Collection
    {
        return $rules->where('kind', $kind)->filter(fn (Rule $rule): bool => $rule->server_id === null || $rule->server_id === $server->id)->values();
    }

    /** @return Collection<int, Rule> */
    private static function waiting(string $kind, Server $server): Collection
    {
        return Rule::query()->with('places')->where('on', true)->where('kind', $kind)->where(fn ($query) => $query->whereNull('server_id')->orWhere('server_id', $server->id))->get();
    }
}
