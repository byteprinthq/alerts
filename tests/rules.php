<?php

// Everything through the real panel and its worker, on a server of its own that is deleted again. Nothing goes outside: up.sh first.
// docker cp . <panel>:/tmp/alertx-src && docker exec <panel> php /tmp/alertx-src/tests/rules.php [node|big|clean]
// big: also 500 alerts at once with three real workers, and a made-up node that does not answer. Only on a panel of your own.
// node: also what takes minutes, with a real node (crash, crash loop, stop, start).
declare(strict_types=1);

use Alerts\Limits;
use Alerts\Look;
use Alerts\Panel;
use Alerts\Place;
use Alerts\Post;
use Alerts\Rule;
use Alerts\Send;
use Alerts\Tell;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Events\Server\OperationCompleted;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class
{
    public function handle($request, $next)
    {
        return $next($request);
    }
});

// "send <place>": one of several workers at the same moment.
if (($argv[1] ?? '') === 'send') {
    $app->instance('request', Request::create((string) config('app.url')));
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    (new Send((int) $argv[2]))->handle();
    exit(0);
}

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want, JSON_UNESCAPED_UNICODE), ', got ', mb_substr((string) json_encode($got, JSON_UNESCAPED_UNICODE), 0, 600), "\n";
    }
};
$last = null;
$seen = '';
$server = null;
$ask = function (?User $user, string $method, string $path, array $body = [], bool $panel = false) use ($app, $kernel, &$last, &$server, &$seen): int {
    $app->forgetScopedInstances();
    // A request of its own reads the settings anew; this script is one long one.
    Limits::read();
    $request = Request::create(($panel ? '/api/admin/extensions/alerts' : "/api/client/servers/$server->uuid/extensions/alerts").$path, $method, $method === 'GET' ? $body : [], server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $method === 'GET' ? null : json_encode($body));
    $app->instance('request', $request);
    $app['auth']->forgetGuards();
    if ($user) {
        $app['auth']->guard('web')->setUser($user->fresh());
    }
    $last = $kernel->handle($request);
    $seen .= $last->getContent();
    if ($last->getStatusCode() >= 500) {
        echo "$path: ", substr((string) $last->getContent(), 0, 900), "\n";
    }

    return $last->getStatusCode();
};
$json = function (?string $key = null) use (&$last): mixed {
    return data_get(json_decode((string) $last->getContent(), true), $key);
};
$until = function (callable $good, int $seconds = 60): bool {
    for ($end = time() + $seconds * 3; time() < $end; usleep(500_000)) {
        if ($good()) {
            return true;
        }
    }

    return false;
};
$box = (string) (dns_get_record('hooks.example.net', DNS_A)[0]['ip'] ?? exit("Run up.sh first.\n"));
dns_get_record('chat.example.net', DNS_A)[0]['ip'] === $box || exit("chat.example.net is not the pretended one.\n");
$control = fn (string $path, array $body = []): array => json_decode((string) file_get_contents("http://$box:8081/$path", false, stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode((object) $body)]])), true);
$got = fn (?string $host = null): array => array_values(array_filter($control('log'), fn (array $one): bool => $host === null || $one['host'] === $host));

// Every run has names of its own and writes down what it made. Only that is deleted, by its number and its name.
$notes = '/tmp/alertx-made.json';
$run = 'alertx-'.strtolower(Str::random(8));
$keep = function (string $kind, int $id, string $name) use ($notes): void {
    $made = is_file($notes) ? json_decode((string) file_get_contents($notes), true) : [];
    $made[$kind][$id] = $name;
    file_put_contents($notes, json_encode($made));
};
$clean = function () use ($notes): void {
    $made = is_file($notes) ? json_decode((string) file_get_contents($notes), true) : [];
    foreach ($made['server'] ?? [] as $id => $uuid) {
        $old = Server::query()->whereKey($id)->where('uuid', $uuid)->first();
        $old === null || app(DeletesServers::class)->withForce()->delete($old);
    }
    foreach ($made['user'] ?? [] as $id => $name) {
        Rule::query()->whereNull('server_id')->where('user_name', $name)->delete();
        Place::query()->whereNull('server_id')->where('user_id', $id)->where('user_name', $name)->delete();
        User::query()->whereKey($id)->where('username', $name)->delete();
    }
    foreach ($made['spot'] ?? [] as $id => $name) {
        Allocation::query()->whereKey($id)->where('ip_alias', $name)->delete();
    }
    is_file($notes) && unlink($notes);
};
$clean();
if (($argv[1] ?? '') === 'clean') {
    exit("Cleaned.\n");
}

$person = function (string $name, bool $admin = false) use ($run, $keep): User {
    $user = User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "$run-$name", 'email' => "$run-$name@example.test", 'name_first' => 'Test', 'name_last' => $name, 'password' => Str::random(60), 'language' => 'en', 'root_admin' => $admin]);
    $keep('user', $user->id, $user->username);

    return $user;
};
[$admin, $owner, $full, $viewer, $weak, $stranger, $next] = [$person('admin', true), $person('owner'), $person('full'), $person('viewer'), $person('weak'), $person('stranger'), $person('next')];
$spot = Allocation::query()->forceCreate(['node_id' => Node::query()->value('id'), 'ip' => '127.0.0.1', 'ip_alias' => $run, 'port' => random_int(40000, 47000)]);
$keep('spot', $spot->id, $run);
$server = app(CreatesServers::class)->create(['name' => 'Alerts test @everyone', 'description' => '', 'owner_id' => $owner->id, 'egg_id' => Egg::query()->where('name', 'Test game')->firstOrFail()->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 256, 'swap' => 0, 'disk' => 500, 'io' => 500, 'cpu' => 100, 'database_limit' => 0, 'allocation_limit' => 1, 'backup_limit' => 2, 'allocation_id' => $spot->id]);
$keep('server', $server->id, $server->uuid);
$settings = new ExtensionSettings('alerts');
$before = $settings->all();
$secret = 'Tok3n_'.str_repeat('aB3-', 15);
$staff = "https://chat.example.net/webhooks/01HZZZZZZZZZZZZZZZZZZZ0002/zrzur_wh_$secret";
$zrzur = "https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$secret";
$web = "https://hooks.example.net/in/$secret?a=1";
// The logs of a busy panel are bigger than the memory of PHP, so they are searched and not read.
$logged = function (string $what): bool {
    exec('grep -qF -e '.escapeshellarg($what).' /app/storage/logs/*.log', $said, $code);

    return $code === 0;
};

try {
    $control('clear');
    $until(fn (): bool => $server->fresh()->status === null, 90);
    $server = $server->fresh();
    $is('installed', null, $server->status);
    $help = fn (User $user, array $rights): Subuser => Subuser::query()->create(['user_id' => $user->id, 'server_id' => $server->id, 'permissions' => $rights]);
    $help($full, ['ext.alerts.view', 'ext.alerts.manage', 'backup.read', 'activity.read', 'user.read']);
    $help($viewer, ['ext.alerts.view']);
    $help($weak, ['ext.alerts.manage', 'ext.alerts.view']);

    // Who may do what.
    $new = ['kind' => 'web', 'name' => 'Own', 'url' => $web, 'language' => 'en', 'zone' => 'UTC', 'quiet' => null, 'together' => 0, 'most' => 30];
    foreach ([['GET', '/', 200, 200], ['GET', '/history', 200, 200], ['POST', '/places', 201, 403], ['POST', '/rules', 422, 403], ['PUT', '/rules/1', 404, 403], ['DELETE', '/rules/1', 404, 403], ['PUT', '/rules/1/on', 404, 403], ['PUT', '/places/1', 404, 403], ['DELETE', '/places/1', 404, 403], ['PUT', '/places/1/on', 404, 403], ['POST', '/places/1/take', 404, 403], ['POST', '/places/1/key', 404, 403], ['POST', '/places/1/test', 404, 403], ['GET', '/posts/1', 404, 404]] as [$method, $path, $may, $mayNot]) {
        $body = $path === '/places' ? $new : [];
        // Numbers of others: 1 is never one of this server.
        $path = str_replace('/1', '/999999999', $path);
        $is("full $method $path", $may, $ask($full, $method, $path, $body));
        $is("viewer $method $path", $mayNot, $ask($viewer, $method, $path, $body));
        $is("stranger $method $path", 404, $ask($stranger, $method, $path, $body));
        $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
        $is("panel, not an administrator $method $path", 403, $ask($owner, $method, $path, $body, true));
    }
    $own = Place::query()->where('server_id', $server->id)->firstOrFail();

    // Wrong input.
    foreach ([['place_kind', ['kind' => 'pigeon']], ['name', ['name' => " \u{200B} "]], ['name', ['name' => str_repeat('x', 61)]], ['language', ['language' => 'xx']], ['zone', ['zone' => 'Moon/Base']], ['quiet', ['quiet' => ['from' => '25:00', 'to' => '07:00']]], ['quiet', ['quiet' => ['from' => '07:00', 'to' => '07:00']]], ['quiet', ['quiet' => 'x']], ['together', ['together' => 61]], ['together', ['together' => '5']], ['most', ['most' => 0]], ['most', ['most' => 31]],
        ['address_web', ['url' => 'http://hooks.example.net/']], ['address_web', ['url' => ['x']]], ['unreachable', ['url' => 'https://127.0.0.1/']], ['unreachable', ['url' => 'https://169.254.169.254/latest']], ['unreachable', ['url' => 'https://database/']], ['unreachable', ['url' => 'https://nothing-here.invalid/']], ['address_zrzur', ['kind' => 'zrzur', 'url' => 'https://hooks.example.net/x']]] as [$stop, $change]) {
        RateLimiter::clear("alerts:address:$full->id");
        $is('place '.json_encode($change), [422, $stop], [$ask($full, 'POST', '/places', $change + $new), $json('stop')]);
    }
    RateLimiter::clear("alerts:address:$full->id");
    foreach ([['kind', ['kind' => 'node']], ['kind', ['kind' => 'x']], ['minutes', ['kind' => 'offline', 'options' => ['minutes' => 0]]], ['over', ['kind' => 'memory', 'options' => ['over' => 101]]], ['gap', ['kind' => 'memory', 'options' => ['gap' => 1]]], ['no_place', ['places' => []]], ['no_place', ['places' => [999999999]]], ['no_place', ['places' => ['1']]]] as [$stop, $change]) {
        $is('rule '.json_encode($change), [422, $stop], [$ask($full, 'POST', '/rules', ['rules' => [$change + ['kind' => 'crash', 'places' => [$own->id]]]]), $json('stop')]);
    }
    foreach (['backup_failed', 'helper_added', 'files_deleted', 'password'] as $kind) {
        $is("without the right to see $kind", [403, 'right'], [$ask($weak, 'POST', '/rules', ['rules' => [['kind' => $kind, 'places' => [$own->id]]]]), $json('stop')]);
    }
    $ask($weak, 'GET', '/');
    $is('weak is not offered it', false, in_array('files_deleted', $json('kinds'), true));

    // Three more places, and one of the owner's mail.
    $make = function (User $user, array $body) use ($ask, $json, $new): int {
        $status = $ask($user, 'POST', '/places', $body + $new);

        return $status === 201 ? $json('id') : -$status;
    };
    $places = ['web' => $own->id, 'staff' => $make($owner, ['kind' => 'zrzur', 'name' => '#staff', 'url' => $staff]), 'zrzur' => $make($owner, ['kind' => 'zrzur', 'name' => 'team', 'url' => $zrzur]), 'mail' => $make($owner, ['kind' => 'mail', 'name' => 'me'])];
    $is('made', true, min($places) > 0);
    $is('mail only once', 409, $ask($owner, 'POST', '/places', ['kind' => 'mail'] + $new));
    $is("somebody else's mail is not changed", 403, $ask($full, 'PUT', "/places/{$places['mail']}", $new));

    // The test button, through the real worker.
    foreach ($places as $kind => $id) {
        $is("test $kind", 202, $ask($owner, 'POST', "/places/$id/test"));
        $post = $json('id');
        // Through the one worker of the panel, which may have a long job before this one.
        $is("test $kind arrives", true, $until(fn (): bool => $ask($viewer, 'GET', "/posts/$post") === 200 && $json('state') === 'sent', 30)
            ?: json_encode(array_intersect_key(Post::query()->find($post)?->getAttributes() ?? [], ['state' => 0, 'tries' => 0, 'why' => 0, 'note' => 0, 'due_at' => 0])).', jobs waiting: '.Illuminate\Support\Facades\Queue::size('standard'));
    }
    $one = $got('chat.example.net')[0];
    $is('Zrzur asked for the message', true, str_ends_with($one['path'], '?wait=true') && str_starts_with($one['path'], '/webhooks/01HZZZZZZZZZZZZZZZZZZZ0002/'));
    $body = json_decode($one['body'], true);
    $is('nobody is called', [['parse' => []], false], [$body['allowed_mentions'], str_contains($body['content'], '@everyone')]);
    $one = $got('hooks.example.net')[0];
    $key = Place::query()->find($places['web'])->secret['key'];
    $is('signed', 'sha256='.hash_hmac('sha256', "{$one['headers']['x-alerts-time']}.{$one['body']}", $key), $one['headers']['x-alerts-signature']);
    $is('its address is whole', "/in/$secret?a=1", $one['path']);
    $is('mail', true, $logged("To: $owner->email"));
    $is('the key only on request', [200, $key], [$ask($full, 'POST', "/places/{$places['web']}/key"), $json('key')]);
    $seen = str_replace($key, '', $seen);
    $is('the panel keeps it closed', false, str_contains((string) DB::table('alertx_places')->where('id', $places['staff'])->value('secret'), $secret));

    $drain = function (?int $place = null): void {
        // The worker is shared with others; the same job is done here so that the tests do not wait for them.
        foreach ($place === null ? Post::query()->whereIn('state', ['waiting', 'sent'])->pluck('place_id')->unique() : [$place] as $id) {
            for ($i = 0; $i < 40 && ! Cache::lock("alerts:send:$id", 1)->get(fn (): bool => true); $i++) {
                usleep(250_000);
            }
            (new Send($id))->handle();
        }
    };
    $rule = function (string $kind, array $to, array $more = []) use ($ask, $owner, $json): Rule {
        $ask($owner, 'POST', '/rules', ['rules' => [$more + ['kind' => $kind, 'places' => $to]]]) === 201 || exit('no rule: '.json_encode($json()));

        return Rule::query()->findOrFail($json('rules.0.id'));
    };

    // A crash loop is one message with a count, however it can be told.
    $crash = $rule('crash', array_values($places), ['again' => true]);
    $control('clear');
    $time = now()->toImmutable();
    for ($i = 1; $i <= 7; $i++) {
        Tell::that('crash', $server, [], "test:$server->id:$i", $time->addSeconds($i));
        $i === 1 && $drain($places['staff']);
        $i === 1 && $drain($places['zrzur']);
        // The same moment, seen by a second worker.
        Tell::that('crash', $server, [], "test:$server->id:$i", $time->addSeconds($i));
    }
    $is('one message for each place', [1, 1, 1, 1], array_map(fn (int $id): int => Post::query()->where('place_id', $id)->where('kind', 'crash')->count(), array_values($places)));
    $is('mail and address wait for the next crash', 0, count($got('hooks.example.net')));
    Post::query()->where('kind', 'crash')->where('server_id', $server->id)->update(['due_at' => now()->subSecond()]);
    $drain();
    foreach (['chat.example.net', 'api.zrzur.com'] as $host) {
        $all = $got($host);
        $is("$host: sent once, then changed", ['POST', 'PATCH'], array_column($all, 'method'));
        $is("$host: the count", true, str_contains(json_decode($all[1]['body'], true)['content'], '7 times'));
        $is("$host: its own message", 1, preg_match('#/messages/01HZZZZZZZZZZZZZZZZZZZ\d{4}$#', $all[1]['path']));
    }
    $all = $got('hooks.example.net');
    $is('address: once, with the count', [1, 7], [count($all), json_decode($all[0]['body'], true)['about'][0]['count'] ?? null]);

    // Ten workers and twenty messages: each arrives once.
    $control('clear');
    foreach (range(1, 20) as $i) {
        Post::query()->create(['place_id' => $places['web'], 'server_id' => $server->id, 'owner_id' => $owner->id, 'kind' => 'start', 'parts' => ["s$server->id" => ['name' => "n$i", 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => []]], 'due_at' => now(), 'first_at' => now(), 'last_at' => now()]);
    }
    Place::query()->whereKey($places['web'])->update(['most' => 30]);
    $all = [];
    $at = microtime(true) + 4;
    for ($i = 0; $i < 10; $i++) {
        $all[] = proc_open([PHP_BINARY, __FILE__, 'send', (string) $places['web'], (string) $at], [], $pipes);
    }
    array_map(proc_close(...), $all);
    // One works for half a minute at most and leaves the rest to the next one.
    $until(fn (): bool => Post::query()->where('place_id', $places['web'])->whereIn('state', ['waiting', 'busy'])->doesntExist());
    $names = array_map(fn (array $one): string => json_decode($one['body'], true)['about'][0]['name'], $got('hooks.example.net'));
    $is('ten workers', [20, 20], [count($names), count(array_unique($names))]);
    Post::query()->where('place_id', $places['web'])->delete();

    // What the other side may answer.
    $start = $rule('start', [$places['web']]);
    $n = 0;
    $told = function () use (&$n, $server, $drain, $places): Post {
        Tell::that('start', $server, [], "test:$server->id:start:".++$n);
        $drain($places['web']);

        return Post::query()->where('place_id', $places['web'])->latest('id')->firstOrFail();
    };
    $reset = function () use ($places, $control): void {
        Post::query()->where('place_id', $places['web'])->delete();
        Place::query()->whereKey($places['web'])->update(['failures' => 0, 'paused_at' => null, 'note' => null]);
        $control('clear');
    };
    foreach ([[['status' => 503], 'waiting', 'trouble', 60], [['status' => 429, 'headers' => ['Retry-After' => '120']], 'waiting', 'busy', 120], [['status' => 400], 'failed', 'refused', null], [['status' => 403], 'failed', 'forbidden', null], [['status' => 404], 'failed', 'missing', null], [['status' => 302, 'headers' => ['Location' => 'https://hooks.example.net/other']], 'failed', 'moved', null], [['wait' => 12], 'waiting', 'slow', 60], [['body' => str_repeat('x', 100_000), 'times' => 20], 'waiting', 'no_answer', 60]] as [$mode, $state, $note, $wait]) {
        $reset();
        $control('mode', ['host' => 'hooks.example.net'] + $mode);
        $post = $told();
        $is("answer $note", [$state, $note], [$post->state, $post->note]);
        $is("answer $note is asked once", 1, count($got('hooks.example.net')));
        $wait !== null && $is("answer $note waits", true, abs(now()->diffInSeconds($post->due_at) - $wait) < 15);
    }
    // Longer every time, then it failed; two of those and the place is paused.
    $reset();
    $control('mode', ['host' => 'hooks.example.net', 'status' => 500]);
    $post = $told();
    $waits = [];
    while ($post->fresh()->state === 'waiting') {
        $waits[] = (int) round(now()->diffInSeconds($post->fresh()->due_at) / 60);
        Post::query()->whereKey($post->id)->update(['due_at' => now()->subSecond()]);
        $drain($places['web']);
    }
    $is('waits longer each time', [[1, 5, 15, 60], 'failed', 5], [$waits, $post->fresh()->state, $post->fresh()->tries]);
    $is('not paused yet', null, Place::query()->find($places['web'])->paused_at);
    $post = $told();
    while ($post->fresh()->state === 'waiting') {
        Post::query()->whereKey($post->id)->update(['due_at' => now()->subSecond()]);
        $drain($places['web']);
    }
    $ask($viewer, 'GET', '/');
    $is('paused after ten', ['paused', 'failing'], [collect($json('places'))->firstWhere('id', $places['web'])['stops'], collect($json('places'))->firstWhere('id', $places['web'])['note']]);
    $is('its person gets a mail', true, $logged('Alerts to Own are paused.'));
    $post = $told();
    $is('nothing goes to a paused place', ['dropped', 'paused'], [$post->state, $post->note]);
    $control('clear');
    $ask($full, 'POST', "/places/{$places['web']}/test");
    $drain($places['web']);
    $until(fn (): bool => Place::query()->find($places['web'])->paused_at === null, 10);
    $is('a test that arrives switches it on again', null, Place::query()->find($places['web'])->paused_at);
    $control('mode', ['host' => 'api.zrzur.com', 'status' => 404]);
    $other = $rule('start', [$places['zrzur']]);
    Tell::that('start', $server, [], "test:$server->id:gone");
    $drain($places['zrzur']);
    $is('a deleted webhook is paused at once', 'gone', Place::query()->find($places['zrzur'])->note);
    $is('a new address switches it on', [200, null], [$ask($owner, 'PUT', "/places/{$places['zrzur']}", ['kind' => 'zrzur', 'name' => 'team', 'url' => $zrzur] + $new), $json('stops')]);
    $other->delete();

    // Not noisy.
    $reset();
    Place::query()->whereKey($places['web'])->update(['together' => 5]);
    $told();
    $is('the first at once', 1, count($got('hooks.example.net')));
    $told();
    $post = $told();
    $is('the next two together, later', ['waiting', 2, 1], [$post->state, $post->parts["s$server->id"]['count'], count($got('hooks.example.net'))]);
    $reset();
    Place::query()->whereKey($places['web'])->update(['together' => 0, 'most' => 2]);
    $told();
    $told();
    $told();
    $post = $told();
    $is('no more than two in an hour', ['waiting', 'limit', 2, 2], [$post->state, $post->note, $post->parts["s$server->id"]['count'], count($got('hooks.example.net'))]);
    $is('until one is an hour old', true, now()->diffInMinutes($post->due_at) > 55);
    $reset();
    Place::query()->whereKey($places['web'])->update(['most' => 30, 'zone' => 'Asia/Tokyo', 'quiet' => json_encode(['from' => now('Asia/Tokyo')->subHour()->format('H:i'), 'to' => now('Asia/Tokyo')->addHours(2)->format('H:i')])]);
    $told();
    $post = $told();
    $is('quiet hours', ['waiting', 'quiet', 0], [$post->state, $post->note, count($got('hooks.example.net'))]);
    $is('until they are over', true, abs(now()->diffInMinutes($post->due_at) - 120) < 2);
    $reset();
    $start->update(['urgent' => true]);
    $is('urgent goes through', 'sent', $told()->state);
    Place::query()->whereKey($places['web'])->update(['quiet' => null, 'zone' => 'UTC']);

    // What the owner of the panel allows reaches the worker, which keeps settings in its memory.
    $reset();
    $settings->set('kinds', ['mail', 'zrzur']);
    $is('a kind that is not allowed is not sent', 'kind', $told()->note);
    Tell::that('start', $server, [], "test:$server->id:worker");
    $is('the real worker knows it', true, $until(fn (): bool => Post::query()->where('place_id', $places['web'])->where('note', 'kind')->count() === 2));
    $settings->set('kinds', ['mail', 'zrzur', 'web']);

    // People who leave.
    $reset();
    $files = $rule('files_deleted', [$places['web'], $places['staff']]);
    Subuser::query()->where('user_id', $full->id)->update(['permissions' => json_encode(['ext.alerts.view'])]);
    Tell::that('files_deleted', $server, ['files' => 1, 'names' => ['x']], "test:$server->id:right");
    $drain();
    $is('may not see it, is not told', 'right', Post::query()->where('place_id', $places['web'])->latest('id')->value('note'));
    Subuser::query()->where('user_id', $full->id)->delete();
    $is('a helper who left gets nothing', 'access', $told()->note);
    $ask($owner, 'GET', '/');
    $is('and the owner sees why', 'access', collect($json('places'))->firstWhere('id', $places['web'])['stops']);
    $is('and may keep it', [200, null], [$ask($owner, 'POST', "/places/{$places['web']}/take"), $json('stops')]);
    $is('then it goes on', 'sent', $told()->state);

    // The server gets a new owner.
    $control('clear');
    $server->update(['owner_id' => $next->id]);
    $post = $told();
    $is('nothing to the places of the former owner', ['owner', 0], [$post->note, count($got())]);
    $is('the new owner sees no name', [200, null, null, 'owner'], [$ask($next, 'GET', '/'), $json('places.0.name'), $json('places.0.host'), $json('places.0.stops')]);
    $is('no history of before', [200, []], [$ask($next, 'GET', '/history'), $json('posts')]);
    $is('cannot test it', 409, $ask($next, 'POST', "/places/{$places['web']}/test"));
    $is('cannot read its key', 409, $ask($next, 'POST', "/places/{$places['web']}/key"));
    $is('cannot choose it', 422, $ask($next, 'POST', '/rules', ['rules' => [['kind' => 'crash', 'places' => [$places['web']]]]]));
    $is('can delete it', 204, $ask($next, 'DELETE', "/places/{$places['zrzur']}"));
    $server->update(['owner_id' => $owner->id]);
    $server = $server->fresh();
    $is('given back, it works again', 'sent', $told()->state);

    // What the panel knows.
    $reset();
    $rule('helper_added', [$places['web']]);
    $rule('password', [$places['web']]);
    $rule('backup_failed', [$places['web']], ['again' => true]);
    $rule('backup_done', [$places['web']]);
    $rule('installed', [$places['web']]);
    Panel::read();
    Activity::event('server:subuser.create')->actor($owner)->subject($server)->property('email', $viewer->email)->log();
    Activity::event('server:file.delete')->actor($viewer)->subject($server)->property(['directory' => '/world', 'files' => ['a.dat', '<@1> @everyone']])->log();
    // As the node writes what came by SFTP: without any event.
    $id = ActivityLog::query()->insertGetId(['event' => 'server:sftp.delete', 'ip' => '127.0.0.1', 'properties' => json_encode(['files' => ['/b.dat']]), 'timestamp' => now(), 'actor_type' => $viewer->getMorphClass(), 'actor_id' => $viewer->id]);
    DB::table('activity_log_subjects')->insert(['activity_log_id' => $id, 'subject_type' => $server->getMorphClass(), 'subject_id' => $server->id]);
    Activity::event('user:account.password-changed')->actor($viewer)->subject($viewer)->log();
    Panel::read();
    Panel::read();
    foreach (['backup_failed' => false, 'backup_done' => true] as $kind => $good) {
        $backup = Backup::query()->forceCreate(['server_id' => $server->id, 'uuid' => (string) Str::uuid(), 'name' => "Night $kind", 'ignored_files' => '[]', 'disk' => 'wings', 'is_successful' => $good, 'completed_at' => now()]);
        Event::dispatch(new OperationCompleted($server->uuid, 'backup', $good, $backup->uuid));
        $backup->forceDelete();
    }
    Event::dispatch(new OperationCompleted($server->uuid, 'reinstall', true, $server->uuid));
    $until(fn (): bool => Post::query()->where('place_id', $places['web'])->whereIn('state', ['waiting', 'busy'])->doesntExist(), 40);
    $left = Post::query()->where('place_id', $places['web'])->where('state', '!=', 'sent')->get(['kind', 'good', 'state', 'note', 'due_at'])->toArray();
    $is('all of it arrived', [], $left);
    $all = array_map(fn (array $one): array => json_decode($one['body'], true), $got('hooks.example.net'));
    $kinds = array_map(fn (array $one): string => $one['event'].($one['good_again'] ? ' good' : ''), $all);
    sort($kinds);
    $count = fn (string $kind): int => array_sum(array_map(fn (array $one): int => $one['event'] === $kind ? $one['about'][0]['values']['files'] : 0, $all));
    $is('what the panel knows', ['backup_failed', 'backup_failed good', 'files_deleted', 'helper_added', 'installed', 'password'], array_values(array_unique($kinds)));
    $is('three files by two ways', 3, $count('files_deleted'));
    $is('no address of a person', false, str_contains((string) json_encode($all), 'example.test"'));

    // The page of the owner of the panel.
    $is('panel: place', 201, $ask($admin, 'POST', '/places', $new, true));
    $id = $json('id');
    $is('panel: rules', 201, $ask($admin, 'POST', '/rules', ['rules' => [['kind' => 'node', 'options' => ['minutes' => 5], 'again' => true, 'places' => [$id]], ['kind' => 'crash', 'places' => [$id]]]], true));
    $is("not the place of a server", 422, $ask($admin, 'POST', '/rules', ['rules' => [['kind' => 'crash', 'places' => [$places['web']]]]], true));
    $is('nor the other way round', 422, $ask($owner, 'POST', '/rules', ['rules' => [['kind' => 'crash', 'places' => [$id]]]]));
    $is('nor its number', 404, $ask($owner, 'DELETE', "/places/$id"));
    $control('clear');
    $crash->update(['on' => false]);
    Tell::that('crash', $server, [], "test:$server->id:panel1");
    Tell::that('crash', Server::query()->where('name', 'Lobby')->firstOrFail(), [], "test:$server->id:panel2");
    Post::query()->where('place_id', $id)->update(['due_at' => now()]);
    $drain($id);
    $is('panel: several servers in one message', [1, 2], [count($got('hooks.example.net')), count(json_decode($got('hooks.example.net')[0]['body'] ?? '{}', true)['about'] ?? [])]);

    // Five hundred servers, made up for the measurement and gone with the transaction. The node is pretended here, nothing else.
    DB::beginTransaction();
    try {
        Rule::query()->whereNull('server_id')->where('user_name', '!=', $admin->username)->update(['on' => false]);
        foreach (['start', 'stop', 'offline', 'back', 'memory', 'disk', 'cpu'] as $kind) {
            Rule::query()->create(['kind' => $kind, 'options' => $kind === 'offline' ? ['minutes' => 10] : (in_array($kind, ['memory', 'disk', 'cpu'], true) ? ['minutes' => 5, 'over' => 90, 'gap' => 60] : []), 'again' => true, 'urgent' => false, 'on' => true, 'user_name' => $admin->username, 'armed_at' => now()])->places()->sync([$id]);
        }
        $rows = $spots = [];
        for ($i = 0; $i < 500; $i++) {
            $spots[] = ['node_id' => $server->node_id, 'ip' => '127.0.0.9', 'port' => 20000 + $i];
        }
        DB::table('allocations')->insert($spots);
        $spots = DB::table('allocations')->where('ip', '127.0.0.9')->pluck('id');
        $like = $server->getAttributes();
        for ($i = 0; $i < 500; $i++) {
            $uuid = (string) Str::uuid();
            $rows[] = ['id' => null, 'uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'name' => "Made up $i", 'allocation_id' => $spots[$i], 'external_id' => null] + $like;
        }
        try {
            DB::table('servers')->insert(array_map(fn (array $row): array => array_diff_key($row, ['id' => 0]), $rows));
        } catch (Throwable $error) {
            echo 'measure: ', substr($error->getMessage(), 0, 300), "\n";
        }
        $filler = str_repeat('x', 2500);
        $say = function (string $state, float $cpu) use ($filler): array {
            return array_map(fn (object $one): array => ['state' => $state, 'utilization' => ['uptime' => 900_000, 'cpu_absolute' => $cpu, 'memory_bytes' => 100_000_000, 'disk_bytes' => 90_000_000], 'configuration' => ['uuid' => $one->uuid, 'settings' => $filler]], DB::table('servers')->get(['uuid'])->all());
        };
        $look = function (array $servers) use ($app): array {
            Cache::lock('alerts:look')->forceRelease();
            Http::swap(new Factory);
            Http::fake(['*/api/servers' => Http::response($servers), '*' => Http::response(['data' => []])]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $from = microtime(true);
            Look::now();

            return [round((microtime(true) - $from) * 1000), count(DB::getQueryLog()), round(memory_get_peak_usage() / 1048576)];
        };
        DB::table('alertx_servers')->delete();
        $calm = $say('running', 10);
        echo 'servers: ', count($calm), "\n";
        echo 'first look: ', implode(' ms, ', $look($calm)), " MB (ms, queries, memory)\n";
        $still = $look($calm);
        echo 'nothing changed: ', implode(' ms, ', $still), " MB\n";
        $is('nothing changed: few questions to the database', true, $still[1] <= 15);
        echo 'all over the processor limit for the first time: ', implode(' ms, ', $look($say('running', 99))), " MB\n";
    } finally {
        DB::rollBack();
        Http::swap(new Factory);
    }

    // What an audit found. Each of these was seen wrong before it was put right.
    $reset();
    $settings->set('kinds', ['mail', 'zrzur', 'web']);
    Rule::query()->where('server_id', $server->id)->delete();
    Subuser::query()->where('user_id', $full->id)->delete();
    $help($full, ['ext.alerts.view', 'ext.alerts.manage', 'backup.read', 'activity.read', 'user.read']);
    $fresh = function () use ($owner, $full, $weak, $admin): void {
        foreach ([$owner, $full, $weak, $admin] as $one) {
            RateLimiter::clear("alerts:address:$one->id");
            RateLimiter::clear("alerts:test:$one->id");
            RateLimiter::clear("alerts:tests:$one->id");
        }
    };
    $fresh();
    $mine = $make($owner, ['name' => 'Audit']);
    $guard = $rule('files_deleted', [$mine]);
    $calm = $rule('start', [$mine]);
    $post = Post::query()->create(['place_id' => $mine, 'server_id' => $server->id, 'owner_id' => $owner->id, 'kind' => 'files_deleted', 'state' => 'sent', 'parts' => ["s$server->id" => ['name' => 'x', 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => ['names' => ['secret.txt']]]], 'first_at' => now(), 'last_at' => now(), 'sent_at' => now()]);
    $whole = ['kind' => 'start', 'options' => [], 'again' => false, 'urgent' => false, 'places' => [$mine]];
    $is('hidden alert: only counted', [200, false, 1], [$ask($weak, 'GET', '/'), in_array($guard->id, array_column($json('rules'), 'id'), true), $json('hidden')]);
    $is('hidden message: not by its number', 404, $ask($weak, 'GET', "/posts/$post->id"));
    $is('hidden message: not in the history', [200, false], [$ask($weak, 'GET', '/history'), str_contains((string) $last->getContent(), 'secret.txt')]);
    $is('hidden alert: not switched off', 404, $ask($weak, 'PUT', "/rules/$guard->id/on", ['on' => false]));
    $is('hidden alert: not turned into another', 404, $ask($weak, 'PUT', "/rules/$guard->id", $whole));
    $is('hidden alert: not deleted', 404, $ask($weak, 'DELETE', "/rules/$guard->id"));
    $is('hidden alert: as it was', ['files_deleted', true], [$guard->fresh()?->kind, $guard->fresh()?->on]);
    foreach ([['DELETE', '', []], ['PUT', '/on', ['on' => false]], ['PUT', '', ['url' => $web.'&b=2'] + $new], ['PUT', '', ['quiet' => ['from' => '00:00', 'to' => '23:59']] + $new]] as [$method, $path, $body]) {
        $is("hidden alert: not silenced through its place: $method $path", [403, 'hidden_rule'], [$ask($weak, $method, "/places/$mine$path", $body), $json('stop')]);
    }
    if (Place::query()->find($mine) === null || $guard->fresh() === null) {
        // It was not held: made again, so that the rest still says something.
        $fresh();
        $mine = Place::query()->whereKey($mine)->exists() ? $mine : $make($owner, ['name' => 'Audit']);
        $guard = $rule('files_deleted', [$mine]);
        $post->replicate()->fill(['place_id' => $mine])->save();
        $post = Post::query()->where('place_id', $mine)->latest('id')->firstOrFail();
    }
    $is('who may see it sees all of it', [200, 0, 200], [$ask($full, 'GET', '/'), $json('hidden'), $ask($full, 'GET', "/posts/$post->id")]);
    $is('who may see it may change it', 200, $ask($full, 'PUT', "/rules/$guard->id/on", ['on' => true]));

    $ask($owner, 'PUT', "/places/$mine/on", ['on' => false]);
    $ask($owner, 'POST', "/places/$mine/test");
    $post = $json('id');
    $is('a test arrives at a paused place', true, $until(fn (): bool => Post::query()->whereKey($post)->value('state') === 'sent', 20));
    $is('but a pause made by a person stays', 'hand', Place::query()->find($mine)->note);
    $ask($owner, 'PUT', "/places/$mine/on", ['on' => true]);

    $sent = 0;
    for ($i = 0; $i < 30 && $ask($owner, 'POST', "/places/$mine/test") === 202; $i++) {
        $sent++;
        RateLimiter::clear("alerts:test:$owner->id");
    }
    $is('tests to one place have an end', [true, 429, 'tests'], [$sent < 10, $last->getStatusCode(), $json('stop')]);
    $until(fn (): bool => Post::query()->where('place_id', $mine)->whereIn('state', ['waiting', 'busy'])->doesntExist(), 20);
    RateLimiter::clear('alerts:all');
    $settings->set('all', 2);
    $control('clear');
    foreach ([1, 2, 3] as $i) {
        Post::query()->create(['place_id' => $mine, 'server_id' => $server->id, 'owner_id' => $owner->id, 'kind' => 'start', 'parts' => ["s$server->id" => ['name' => "n$i", 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => []]], 'due_at' => now(), 'first_at' => now(), 'last_at' => now()]);
    }
    $drain($mine);
    $is('the whole panel has a limit', [2, 'panel'], [count($got()), Post::query()->where('place_id', $mine)->where('state', 'waiting')->value('note')]);
    $fresh();
    RateLimiter::clear("alerts:tests:place:$mine");
    $is('also for tests', [429, 'panel_full'], [$ask($owner, 'POST', "/places/$mine/test"), $json('stop')]);
    $settings->forget('all');
    RateLimiter::clear('alerts:all');
    Post::query()->where('place_id', $mine)->delete();

    $fresh();
    $is('only port 443', [422, 'port'], [$ask($full, 'POST', '/places', ['url' => 'https://hooks.example.net:8443/x'] + $new), $json('stop')]);
    foreach (['https://127.0.0.1/', 'https://nothing-here.invalid/', 'https://database/'] as $url) {
        $is("one sentence for people: $url", [422, 'unreachable'], [$ask($full, 'POST', '/places', ['url' => $url] + $new), $json('stop')]);
    }
    $is('the owner of the panel reads more', [422, 'private'], [$ask($admin, 'POST', '/places', ['url' => 'https://127.0.0.1/'] + $new), $json('stop')]);
    $settings->set('ports', ['8443']);
    $id = $make($full, ['url' => 'https://hooks.example.net:8443/x', 'name' => 'Port']);
    $is('a port the owner allows', true, $id > 0);
    $settings->forget('ports');
    $ask($full, 'POST', "/places/$id/test");
    $post = $json('id');
    $until(fn (): bool => Post::query()->whereKey($post)->value('state') === 'failed', 20);
    $is('not sent when it is no longer allowed', 'port', Post::query()->whereKey($post)->value('note'));
    foreach ([['status' => 404], ['status' => 403], ['status' => 500], ['status' => 302], ['wait' => 12]] as $mode) {
        $fresh();
        RateLimiter::clear("alerts:tests:place:$mine");
        $control('mode', ['host' => 'hooks.example.net'] + $mode);
        $is('a test '.json_encode($mode), [202, null], [$ask($owner, 'POST', "/places/$mine/test"), $json('stop')]);
        $post = $json('id');
        $until(fn (): bool => Post::query()->whereKey($post)->value('state') === 'failed', 20);
        $is('people read one answer '.json_encode($mode), [200, 'unexpected', null], [$ask($owner, 'GET', "/posts/$post"), $json('note'), $json('code')]);
        $is('the owner of the panel reads which', true, $ask($admin, 'GET', "/posts/$post") === 200 && $json('note') !== 'unexpected');
    }
    $control('clear');

    $is('the key: not for every manager', 403, $ask($full, 'POST', "/places/$mine/key"));
    $is('the key: for the owner of the server', [200, 48], [$ask($owner, 'POST', "/places/$id/key"), strlen((string) $json('key'))]);
    $old = Place::query()->find($mine)->secret['key'];
    $is('the key: a new one for others', [200, true], [$ask($full, 'POST', "/places/$mine/key", ['new' => true]), $json('key') !== null && $json('key') !== $old]);
    $seen = str_replace([$old, (string) $json('key'), Place::query()->find($id)->secret['key']], '', $seen);
    $is('and it is written down', true, ActivityLog::query()->where('event', 'server:alerts.key-new')->where('actor_id', $full->id)->exists());
    $is('the key: not a second time', 403, $ask($full, 'POST', "/places/$mine/key"));
    $old = Place::query()->find($mine)->secret['key'];
    $ask($full, 'PUT', "/places/$mine", ['url' => $web.'&c=3']);
    $is('another address by another person has another key', false, Place::query()->find($mine)->secret['key'] === $old);

    $keep = ['language' => 'ar', 'zone' => 'Asia/Tokyo', 'quiet' => ['from' => '23:00', 'to' => '07:00'], 'together' => 15, 'most' => 7];
    $ask($owner, 'PUT', "/places/$mine", $keep + $new);
    $is('what is left out stays', [200, 'Other', ...array_values($keep)], [$ask($owner, 'PUT', "/places/$mine", ['name' => 'Other']), $json('name'), ...array_map(fn (string $one): mixed => $json($one), array_keys($keep))]);
    $is('nothing there is nothing', [200, null], [$ask($owner, 'PUT', "/places/$mine", ['quiet' => null]), $json('quiet')]);
    $disk = $rule('disk', [$mine], ['options' => ['minutes' => 7, 'over' => 77, 'gap' => 33], 'again' => true, 'urgent' => true]);
    $is('also of an alert', [200, 7, 77, 33, true, true, [$mine]], [$ask($owner, 'PUT', "/rules/$disk->id", ['kind' => 'disk']), $json('options.minutes'), $json('options.over'), $json('options.gap'), $json('again'), $json('urgent'), $json('places')]);

    // Alerts without a place are still there, and a new place can take them.
    $ask($owner, 'DELETE', "/places/$mine");
    $is('no place is left for them', [200, []], [$ask($owner, 'GET', '/'), collect($json('rules'))->firstWhere('id', $disk->id)['places']]);
    $fresh();
    $mine = $make($owner, ['name' => 'Again', 'lost' => true]);
    $ask($owner, 'GET', '/');
    $is('a new place takes them', [$mine], collect($json('rules'))->firstWhere('id', $disk->id)['places']);
    foreach ([['cut_zrzur', 'https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001'], ['cut_zrzur', 'https://api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/abc'], ['number_zrzur', "https://api.zrzur.com/webhooks/$secret"], ['start', "api.zrzur.com/webhooks/01HZZZZZZZZZZZZZZZZZZZ0001/zrzur_wh_$secret"], ['address_zrzur', 'https://api.zrzur.com/channels/1/2']] as [$stop, $url]) {
        $fresh();
        $is("which part is missing: $stop", [422, $stop], [$ask($owner, 'POST', '/places', ['kind' => 'zrzur', 'url' => $url] + $new), $json('stop')]);
    }

    // An answer without an end.
    foreach (['flood', 'drip'] as $how) {
        Post::query()->where('place_id', $mine)->delete();
        $control('mode', ['host' => 'hooks.example.net', 'endless' => $how]);
        $post = Post::query()->create(['place_id' => $mine, 'server_id' => $server->id, 'owner_id' => $owner->id, 'kind' => 'start', 'parts' => ["s$server->id" => ['name' => 'n', 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => []]], 'due_at' => now(), 'first_at' => now(), 'last_at' => now()]);
        $from = microtime(true);
        $drain($mine);
        $is("endless answer, $how", ['waiting', true], [$post->fresh()->state, microtime(true) - $from < ($how === 'flood' ? 5 : 14)]);
        echo "endless answer, $how: ", round(microtime(true) - $from, 1), " s, {$post->fresh()->note}\n";
    }
    $control('clear');

    // The right goes while the message waits.
    $guard = $make($full, ['name' => 'Leaves']);
    $wait = $rule('files_deleted', [$guard]);
    Tell::that('files_deleted', $server, ['files' => 1, 'names' => ['late.txt']], "test:$server->id:late", now()->toImmutable());
    $post = Post::query()->where('place_id', $guard)->latest('id')->firstOrFail();
    $post->state === 'waiting' || $until(fn (): bool => $post->fresh()->state !== 'busy', 10);
    $post = Post::query()->create(['place_id' => $guard, 'server_id' => $server->id, 'owner_id' => $owner->id, 'kind' => 'files_deleted', 'parts' => ["s$server->id" => ['name' => 'n', 'link' => '/', 'count' => 1, 'first' => time(), 'last' => time(), 'values' => ['names' => ['late.txt']]]], 'due_at' => now()->addMinutes(10), 'first_at' => now(), 'last_at' => now()]);
    $control('clear');
    Subuser::query()->where('user_id', $full->id)->update(['permissions' => json_encode(['ext.alerts.view', 'ext.alerts.manage'])]);
    $post->update(['due_at' => now()]);
    $drain($guard);
    $is('a right lost while the message waited', ['dropped', 'right', 0], [$post->fresh()->state, $post->fresh()->note, count($got())]);
    $wait->delete();

    if (($argv[1] ?? '') === 'big') {
        $settings->set('all', 100_000);
        $control('clear');
        Rule::query()->where('server_id', $server->id)->delete();
        $ids = [];
        foreach (range(1, 500) as $i) {
            $one = Place::query()->create(['kind' => 'web', 'name' => "many $i", 'server_id' => $server->id, 'owner_id' => $owner->id, 'user_id' => $owner->id, 'user_name' => $owner->username, 'secret' => ['url' => "https://hooks.example.net/many/$i", 'key' => 'k', 'by' => $owner->id], 'host' => 'hooks.example.net', 'language' => 'en', 'zone' => 'UTC', 'together' => 0, 'most' => 30]);
            $many = Rule::query()->create(['kind' => 'start', 'options' => [], 'again' => false, 'urgent' => false, 'server_id' => $server->id, 'on' => true, 'user_name' => $owner->username, 'armed_at' => now()]);
            $many->places()->attach($one->id);
            $ids[] = $one->id;
        }
        $all = [];
        for ($i = 0; $i < 2; $i++) {
            $all[] = proc_open([PHP_BINARY, '/app/artisan', 'queue:work', '--queue=high,standard,low', '--max-time=90', '--sleep=1', '--tries=3'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        }
        sleep(3);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $from = microtime(true);
        Tell::that('start', $server, [], "test:$server->id:many");
        echo '500 alerts at once: told in ', round((microtime(true) - $from) * 1000), ' ms, ', count(DB::getQueryLog()), ' queries', "\n";
        DB::disableQueryLog();
        $until(fn (): bool => Post::query()->whereIn('place_id', $ids)->where('state', 'sent')->count() === 500, 30);
        echo 'all sent after ', round(microtime(true) - $from, 1), " s by three workers\n";
        $paths = array_count_values(array_filter(array_column($got('hooks.example.net'), 'path'), fn (string $path): bool => str_starts_with($path, '/many/')));
        $is('500 at once: each arrives, and once', [500, 1], [count($paths), max($paths ?: [0])]);
        foreach ($all as $one) {
            proc_terminate($one);
            proc_close($one);
        }
        Place::query()->whereIn('id', $ids)->delete();
        $settings->forget('all');

        // A node that never answers, made up; the others go on.
        Rule::query()->whereNull('server_id')->where('user_name', $admin->username)->delete();
        $fresh();
        $ask($admin, 'POST', '/places', ['name' => 'Nodes'] + $new, true);
        $id = $json('id');
        $ask($admin, 'POST', '/rules', ['rules' => [['kind' => 'node', 'options' => ['minutes' => 1], 'again' => true, 'places' => [$id]]]], true);
        $gone = Node::query()->firstOrFail()->replicate(['uuid', 'daemon_token_id', 'daemon_token'])->forceFill(['uuid' => (string) Str::uuid(), 'name' => "$run-node", 'fqdn' => '10.255.255.1', 'daemon_token_id' => Str::random(16), 'daemon_token' => encrypt(Str::random(64))]);
        $gone->saveQuietly();
        try {
            $from = microtime(true);
            Look::now();
            echo 'a look with a node that does not answer: ', round(microtime(true) - $from, 1), " s\n";
            $is('node away: not told at once', 0, Post::query()->where('place_id', $id)->count());
            $is('node away: told after its time', true, $until(function () use ($id): bool {
                Look::now();
                sleep(3);

                return Post::query()->where('place_id', $id)->where('kind', 'node')->where('good', false)->exists();
            }, 40));
            $gone->forceFill(['fqdn' => Node::query()->whereKeyNot($gone->id)->value('fqdn')])->saveQuietly();
            $is('node away: only this one', ["$run-node"], array_values(array_unique(array_merge(...array_map(fn (Post $one): array => array_column($one->parts, 'name'), Post::query()->where('place_id', $id)->get()->all())))));
        } finally {
            DB::table('alertx_nodes')->where('node_id', $gone->id)->delete();
            DB::table('nodes')->where('id', $gone->id)->where('name', "$run-node")->delete();
        }
    }

    // Nothing of the addresses anywhere it does not belong.
    $is('no address in any answer', false, str_contains($seen, $secret));
    $is('no address in the log', false, $logged($secret));
    $is('no address in the activity log', false, ActivityLog::query()->where('properties', 'like', "%$secret%")->exists());
    $is('no address in the queue', false, DB::table('failed_jobs')->where('payload', 'like', "%$secret%")->orWhere('exception', 'like', "%$secret%")->exists());

    if (($argv[1] ?? '') === 'node') {
        // The real scheduler, the real worker, a real node; the game is pretended.
        Rule::query()->where('server_id', $server->id)->delete();
        Rule::query()->whereNull('server_id')->where('user_name', $admin->username)->delete();
        Post::query()->where('server_id', $server->id)->delete();
        $control('clear');
        foreach (['crash', 'start', 'stop', 'back'] as $kind) {
            $rule($kind, [$places['staff']]);
        }
        $rule('offline', [$places['staff']], ['options' => ['minutes' => 2], 'again' => true]);
        $rule('memory', [$places['staff']], ['options' => ['minutes' => 1, 'over' => 1, 'gap' => 60]]);
        $client = Daemon::server($server);
        $state = fn (): string => (string) $client->details()['state'];
        $words = fn (): array => array_values(array_map(fn (Post $post): string => $post->kind.($post->good ? ' good' : '').':'.array_sum(array_column($post->parts, 'count')), Post::query()->where('server_id', $server->id)->where('state', 'sent')->orderBy('id')->get()->all()));
        $has = fn (string $what): Closure => fn (): bool => array_any($words(), fn (string $one): bool => str_starts_with($one, "$what:"));
        $wait = function (int $seconds): void {
            sleep($seconds);
        };
        $until(fn (): bool => DB::table('alertx_servers')->where('server_id', $server->id)->exists(), 60);
        $client->power('start');
        $is('node: started', true, $until($has('start'), 90));
        $is('node: memory', true, $until($has('memory'), 90));
        $wait(65);
        $client->commands('crash');
        $is('node: crashed', true, $until($has('crash'), 120));
        $until(fn (): bool => $state() === 'running', 30);
        $wait(70);
        $client->commands('crash');
        $is('node: the second crash is in the same message', true, $until(fn (): bool => in_array('crash:2', $words(), true), 120));
        $is('node: and changed there', true, $until(fn (): bool => in_array('PATCH', array_column($got('chat.example.net'), 'method'), true), 120));
        $until(fn (): bool => $state() !== 'offline', 5) || $client->power('start');
        $wait(65);
        Activity::event('server:power.stop')->actor($owner)->subject($server)->log();
        $client->power('stop');
        $is('node: stopped', true, $until($has('stop'), 90));
        $is('node: stays offline', true, $until($has('offline'), 120));
        $client->power('start');
        $is('node: online again', true, $until($has('offline good'), 90));
        echo 'told: ', implode(', ', $words()), "\n";
        echo 'messages: ', implode(' | ', array_map(fn (array $one): string => $one['method'].' '.str_replace("\n", ' / ', json_decode($one['body'], true)['content']), $got('chat.example.net'))), "\n";
    }
} finally {
    array_map($settings->forget(...), array_keys((new ExtensionSettings('alerts'))->all()));
    $settings->setMany($before);
    $clean();
}
echo $wrong ? "$wrong of $asked wrong\n" : "All $asked right\n";
exit($wrong ? 1 : 0);
