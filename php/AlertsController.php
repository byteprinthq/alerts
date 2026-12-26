<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The page of one server, and without a server the page of the owner of the panel. Every action asks for its own right first.
 */
final class AlertsController
{
    /** Messages in one page of the history. */
    private const int PAGE = 30;

    public function index(Request $request): JsonResponse
    {
        $server = $this->may($request, 'view');
        $user = $request->user();
        $places = $this->places($server)->with(['user', 'server.subusers'])->orderBy('id')->get();

        $tests = $this->posts($server)->whereIn('id', $this->posts($server)->where('test', true)->groupBy('place_id')->selectRaw('max(id)'))->get()->keyBy('place_id');
        $rules = $this->seen($request, $server, $this->rules($server))->with('places')->orderBy('id')->get();

        return new JsonResponse([
            'places' => $places->map(fn (Place $place): array => $place->shown($user) + ['tested' => $place->stops() === 'owner' ? null : $tests->get($place->id)?->shown($place, $user)])->values(),
            'rules' => $rules->map(fn (Rule $rule): array => $rule->shown())->values(),
            // So that nobody wonders why the panel says that no more fit, or why a place may not be deleted.
            'hidden' => $this->rules($server)->count() - $rules->count(),
            'monitor' => $server === null ? null : Monitor::query()->with(['user', 'server.subusers'])->find($server->id)?->shown(),
            'limits' => Limits::shown($server),
            'bot' => Bots::present(),
            'kinds' => array_values(array_filter(Kinds::all($server === null), fn (string $kind): bool => $this->sees($request, $server, $kind))),
            'knows' => ['memory' => $server === null || $server->memory > 0, 'disk' => $server === null || $server->disk > 0, 'cpu' => $server === null || $server->cpu > 0],
            'language' => in_array($user->language, Shape::LANGUAGES, true) ? $user->language : (str_starts_with((string) $user->language, 'zh') ? 'zh-Hans' : 'en'),
            'me' => $user->username,
        ]);
    }

    public function makePlace(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $kind = $request->input('kind');
        throw_unless(is_string($kind) && in_array($kind, Limits::kindsOf($server), true), new Refused('place_kind'));
        $place = new Place(['kind' => $kind, 'server_id' => $server?->id, 'owner_id' => $server?->owner_id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username] + Shape::place($request->all()));
        // "Zrzur" without an address: the private chat with the bot.
        $bot = $kind === 'zrzur' && ! $request->filled('url') && Bots::present();
        if ($kind !== 'mail' && ! $bot) {
            $this->slowly($request, 'address', 20);
            $this->put($place, $this->address($request, $kind), $request->user());
        }
        $this->alone($server, function () use ($server, $place, $bot): void {
            throw_if($this->places($server)->count() >= Limits::placesOf($server), new Refused('places_full', 409, ['count' => Limits::placesOf($server)]));
            throw_if($bot && $this->places($server)->where('kind', 'zrzur')->whereNull('secret')->where('user_id', $place->user_id)->exists(), new Refused('bot_twice', 409));
            throw_if($place->kind === 'mail' && $this->places($server)->where('kind', 'mail')->where('user_id', $place->user_id)->exists(), new Refused('mail_twice', 409));
            $place->save();
        });
        $this->log('place-create', $server, $place->name);
        if ($request->boolean('lost')) {
            // Alerts whose last place was deleted go here from now on.
            foreach ($this->seen($request, $server, $this->rules($server))->whereDoesntHave('places')->get() as $rule) {
                $rule->places()->attach($place->id);
                $this->log('update', $server, $rule->kind);
            }
        }

        return new JsonResponse($place->fresh()->shown($request->user()), 201);
    }

    public function changePlace(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server);
        // Whose mail it is decides about it. Others may delete it.
        throw_if($place->personal() && $place->user_id !== $request->user()->id, new Refused('not_yours', 403));
        $this->quietly($request, $server, $place);
        // What is not in the request stays as it is.
        $place->fill(Shape::place($request->all() + ['most' => min($place->most, Limits::most())] + $place->only(['name', 'language', 'zone', 'quiet', 'together'])));
        // Telegram has no address to type: the token and the chat are it.
        if (! $place->personal() && ($place->kind === 'telegram' ? $request->filled('token') || $request->filled('chat') : $request->filled('url'))) {
            $this->slowly($request, 'address', 20);
            $new = $this->put($place, $this->address($request, $place->kind), $request->user());
            // Whoever gives the address is the one it belongs to from now on.
            $place->fill(['user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'failures' => 0, 'paused_at' => null, 'note' => null]);
        }
        $place->save();
        // The quiet hours may just have ended, or the limit gone up.
        Post::query()->where('place_id', $place->id)->where('state', 'waiting')->whereIn('note', ['quiet', 'limit'])->toBase()->update(['due_at' => now()]);
        $this->log('place-update', $server, $place->name);
        if ($new ?? false) {
            $this->log('key-new', $server, $place->name);
        }

        return new JsonResponse($place->fresh()->shown($request->user()));
    }

    public function turnPlace(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server);
        throw_if($place->personal() && $place->user_id !== $request->user()->id && $request->boolean('on'), new Refused('not_yours', 403));
        $request->boolean('on') || $this->quietly($request, $server, $place);
        $place->update($request->boolean('on') ? ['paused_at' => null, 'note' => null, 'failures' => 0] : ['paused_at' => $place->paused_at ?? now(), 'note' => 'hand']);
        $this->log($request->boolean('on') ? 'place-resume' : 'place-pause', $server, $place->name);

        return new JsonResponse($place->fresh()->shown($request->user()));
    }

    /** The person it belonged to left. Somebody who is still here answers for it now. */
    public function takePlace(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server);
        throw_unless(! $place->personal() && in_array($place->stops(), ['person', 'access'], true), new Refused('not_yours', 409));
        $this->quietly($request, $server, $place);
        // The key stays with the one who gave the address: whoever takes over may only make a new one.
        $place->update(['user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'secret' => $place->secret + ['by' => $place->user_id]]);
        $this->log('place-take', $server, $place->name);

        return new JsonResponse($place->fresh()->shown($request->user()));
    }

    public function dropPlace(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server, true);
        $place->stops() === 'owner' || $this->quietly($request, $server, $place);
        $name = $place->stops() === 'owner' ? '' : $place->name;
        $place->delete();
        $this->log('place-delete', $server, $name);

        return new JsonResponse(null, 204);
    }

    /** Only on request, and it is written down. Others than its maker and the owner of the server see a key once, when they make a new one. */
    public function key(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server);
        throw_unless($place->kind === 'web', new Refused('no_key'));
        throw_unless($request->boolean('new') || $place->keyFor($request->user()), new Refused('key_right', 403));
        if ($request->boolean('new')) {
            $this->quietly($request, $server, $place);
            $place->update(['secret' => ['key' => Str::random(48)] + $place->secret]);
        }
        $this->log($request->boolean('new') ? 'key-new' : 'key-show', $server, $place->name);

        return new JsonResponse(['key' => $place->secret['key']]);
    }

    /** The message is sent in the queue like every other; the page asks what became of it. */
    public function test(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $place = $this->place($request, $server);
        $stops = $place->stops();
        throw_if($stops !== null && $stops !== 'paused', new Refused("stops_$stops", 409));
        $this->slowly($request, 'test', 6);
        throw_if(Limits::full(), new Refused('panel_full', 429));
        foreach (["alerts:tests:place:$place->id" => 6, "alerts:tests:{$request->user()->id}" => 12] as $key => $most) {
            throw_unless(RateLimiter::attempt($key, $most, fn (): bool => true, 3600), new Refused('tests', 429));
        }
        $now = now()->toImmutable();
        $post = Post::query()->create([
            'place_id' => $place->id, 'server_id' => $server?->id, 'owner_id' => $server?->owner_id, 'kind' => 'test', 'test' => true, 'due_at' => $now, 'first_at' => $now, 'last_at' => $now,
            'parts' => [$server === null ? 'n0' : "s$server->id" => ['name' => $server->name ?? (string) config('app.name', 'Pterodactyl'), 'link' => $server === null ? '/' : "/server/$server->uuidShort", 'count' => 1, 'first' => $now->getTimestamp(), 'last' => $now->getTimestamp(), 'values' => []]],
        ]);
        Send::soon($place->id);

        return new JsonResponse($post->fresh()->shown($place, $request->user()), 202);
    }

    public function post(Request $request): JsonResponse
    {
        $server = $this->may($request, 'view');

        $post = $this->seen($request, $server, $this->posts($server), ['test'])->with('place')->findOrFail((int) $request->route('post'));

        return new JsonResponse($post->shown($post->place, $request->user()));
    }

    public function history(Request $request): JsonResponse
    {
        $server = $this->may($request, 'view');
        $before = $request->integer('before');
        $posts = $this->seen($request, $server, $this->posts($server), ['test'])->with('place')->when($before > 0, fn (Builder $query) => $query->where('id', '<', $before))
            ->when($request->query('only') === 'failed', fn (Builder $query) => $query->whereIn('state', ['failed', 'dropped']))
            ->latest('id')->limit(self::PAGE + 1)->get();

        return new JsonResponse(['posts' => $posts->take(self::PAGE)->map(fn (Post $post): array => $post->shown($post->place, $request->user()))->values(), 'more' => $posts->count() > self::PAGE]);
    }

    /** The push address of an uptime monitor: one for a server, called while it runs. */
    public function setMonitor(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        abort_if($server === null, 404);
        throw_unless(in_array('web', Limits::kindsOf($server), true), new Refused('place_kind'));
        $this->slowly($request, 'address', 20);
        $address = $this->address($request, 'web');
        $monitor = Monitor::query()->updateOrCreate(['server_id' => $server->id], ['owner_id' => $server->owner_id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'secret' => ['url' => $address['url']], 'host' => $address['host'], 'called_at' => null, 'good' => null]);
        $this->log('monitor-set', $server, $address['host']);

        return new JsonResponse($monitor->load(['user', 'server.subusers'])->shown());
    }

    public function dropMonitor(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        abort_if($server === null, 404);
        $monitor = Monitor::query()->findOrFail($server->id);
        $monitor->delete();
        $this->log('monitor-remove', $server, $monitor->host);

        return new JsonResponse(null, 204);
    }

    /** One alert, or a ready set of several. */
    public function makeRules(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $given = $request->input('rules');
        throw_unless(is_array($given) && $given !== [] && count($given) <= count(Kinds::all(true)), new Refused('kind'));
        $all = array_map(function (mixed $one) use ($request, $server): array {
            $one = is_array($one) ? $one : [];

            return [$this->shaped($request, $server, $one), $this->targets($server, $one['places'] ?? null)];
        }, array_values($given));
        $made = $this->alone($server, fn (): array => DB::transaction(function () use ($request, $server, $all): array {
            throw_if($this->rules($server)->count() + count($all) > Limits::rules(), new Refused('rules_full', 409, ['count' => Limits::rules()]));

            return array_map(function (array $one) use ($request, $server): Rule {
                $rule = Rule::query()->create($one[0] + ['server_id' => $server?->id, 'on' => true, 'user_name' => $request->user()->username, 'armed_at' => now()]);
                $rule->places()->sync($one[1]);

                return $rule->load('places');
            }, $all);
        }));
        foreach ($made as $rule) {
            $this->log('create', $server, $rule->kind);
        }

        return new JsonResponse(['rules' => array_map(fn (Rule $rule): array => $rule->shown(), $made)], 201);
    }

    public function changeRule(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $rule = $this->rule($request, $server);
        // What is not in the request stays as it is; the numbers only as long as it is about the same.
        $same = $request->input('kind', $rule->kind) === $rule->kind;
        $given = $request->input('options');
        $new = $this->shaped($request, $server, ['options' => $same ? (is_array($given) ? $given : []) + $rule->options : $given] + $request->all() + ['kind' => $rule->kind, 'again' => $rule->again, 'urgent' => $rule->urgent]);
        $places = $request->has('places') ? $this->targets($server, $request->input('places')) : $rule->places()->allRelatedIds()->all();
        DB::transaction(function () use ($rule, $new, $places): void {
            if ($new['kind'] !== $rule->kind || $new['options'] != $rule->options) {
                // It begins anew, or a limit that was just raised would still count as passed.
                DB::table('alertx_open')->where('rule_id', $rule->id)->delete();
                $rule->armed_at = now();
            }
            $rule->fill($new)->save();
            $rule->places()->sync($places);
        });
        $this->log('update', $server, $rule->kind);

        return new JsonResponse($rule->load('places')->shown());
    }

    public function turnRule(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $rule = $this->rule($request, $server);
        $on = $request->boolean('on');
        if ($on && ! $rule->on) {
            DB::table('alertx_open')->where('rule_id', $rule->id)->delete();
            $rule->armed_at = now();
        }
        $rule->on = $on;
        $rule->save();
        $this->log($on ? 'on' : 'off', $server, $rule->kind);

        return new JsonResponse($rule->load('places')->shown());
    }

    public function dropRule(Request $request): JsonResponse
    {
        $server = $this->may($request, 'manage');
        $rule = $this->rule($request, $server);
        $rule->delete();
        $this->log('delete', $server, $rule->kind);

        return new JsonResponse(null, 204);
    }

    /** @param array<string, mixed> $in @return array{kind: string, options: array<string, int>, again: bool, urgent: bool} */
    private function shaped(Request $request, ?Server $server, array $in): array
    {
        $rule = Shape::rule($in, $server === null);
        // Nobody lets themselves be told what they may not see.
        throw_unless($this->sees($request, $server, $rule['kind']), new Refused('right', 403));

        return $rule;
    }

    /** @return list<int> */
    private function targets(?Server $server, mixed $ids): array
    {
        throw_unless(is_array($ids) && $ids !== [] && array_all($ids, fn (mixed $id): bool => is_int($id)), new Refused('no_place'));
        $ids = array_values(array_unique($ids));
        $found = $this->places($server)->whereKey($ids)->when($server !== null, fn (Builder $query) => $query->where('owner_id', $server->owner_id))->pluck('id')->all();
        throw_unless(count($found) === count($ids), new Refused('no_place'));

        return $found;
    }

    /** Another person's address gets a key of its own. @param array{url: string, host: string} $address @return bool whether an old key was replaced */
    private function put(Place $place, array $address, User $by): bool
    {
        $old = $place->secret['key'] ?? null;
        $keep = $old !== null && $place->keyBy() === $by->id;
        $place->secret = ['url' => $address['url'], 'by' => $by->id] + array_intersect_key($address, ['chat' => 0, 'topic' => 0, 'token' => 0]) + ($place->kind === 'web' ? ['key' => $keep ? $old : Str::random(48)] : []);
        $place->host = $address['host'];

        return $old !== null && ! $keep;
    }

    /** What is wrong with an address in the network of the panel is for the owner of the panel; others could find out with it what is there. @return array{url: string, host: string, chat?: string, topic?: string, token?: string} */
    private function address(Request $request, string $kind): array
    {
        try {
            return Shape::address($kind, $request->input('url'), $request->only(['token', 'chat']));
        } catch (Refused $no) {
            throw in_array($no->getMessage(), ['private', 'unknown'], true) && ! $request->user()->root_admin ? new Refused('unreachable') : $no;
        }
    }

    /** Nobody silences or leads away an alert they may not see through the place it goes to. */
    private function quietly(Request $request, ?Server $server, Place $place): void
    {
        $all = $this->rules($server)->whereHas('places', fn (Builder $query) => $query->whereKey($place->id));
        throw_if($place->user_id !== $request->user()->id && (clone $all)->count() > $this->seen($request, $server, $all)->count(), new Refused('hidden_rule', 403));
    }

    /**
     * The one filter for lists, the history and a single one by its number.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<T> $query
     * @param list<string> $more
     * @return Builder<T>
     */
    private function seen(Request $request, ?Server $server, Builder $query, array $more = []): Builder
    {
        return $query->whereIn('kind', [...array_filter(Kinds::all($server === null), fn (string $kind): bool => $this->sees($request, $server, $kind)), ...$more]);
    }

    private function sees(Request $request, ?Server $server, string $kind): bool
    {
        $right = Kinds::right($kind);

        return $server === null || $right === null || $request->user()->can($right, $server);
    }

    /** @return Builder<Place> */
    private function places(?Server $server): Builder
    {
        return Place::query()->where('server_id', $server?->id);
    }

    /** @return Builder<Rule> */
    private function rules(?Server $server): Builder
    {
        return Rule::query()->where('server_id', $server?->id);
    }

    /** What was sent for a former owner is not shown to the next one. @return Builder<Post> */
    private function posts(?Server $server): Builder
    {
        return Post::query()->where('server_id', $server?->id)->where('owner_id', $server?->owner_id);
    }

    private function place(Request $request, ?Server $server, bool $strange = false): Place
    {
        $place = $this->places($server)->with(['user', 'server.subusers'])->findOrFail((int) $request->route('place'));
        throw_if(! $strange && $place->stops() === 'owner', new Refused('stops_owner', 409));

        return $place;
    }

    private function rule(Request $request, ?Server $server): Rule
    {
        return $this->seen($request, $server, $this->rules($server))->findOrFail((int) $request->route('rule'));
    }

    /** @template T @param callable(): T $do @return T */
    private function alone(?Server $server, callable $do): mixed
    {
        return Cache::lock('alerts:save:'.($server->id ?? 'panel'), 20)->block(10, $do);
    }

    private function slowly(Request $request, string $what, int $most): void
    {
        throw_unless(RateLimiter::attempt("alerts:$what:{$request->user()->id}", $most, fn (): bool => true), new Refused('slowly', 429));
    }

    private function log(string $what, ?Server $server, string $name): void
    {
        $log = Activity::event(($server === null ? 'admin' : 'server').":alerts.$what")->property('name', $name);
        ($server === null ? $log : $log->subject($server))->log();
    }

    /** @return Server|null null: the page of the owner of the panel */
    private function may(Request $request, string $right): ?Server
    {
        $server = $request->route('server');
        abort_unless($server instanceof Server ? $request->user()->can("ext.alerts.$right", $server) : $request->user()->root_admin, 403);

        return $server instanceof Server ? $server : null;
    }
}
