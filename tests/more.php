<?php

// Telegram, ntfy and Slack as places, the push address of an uptime monitor and what stands above the console. The services are pretended
// (Http::fake): nothing leaves the panel, everything in the database is rolled back.
// docker cp . <panel>:/tmp/more-alerts && docker exec <panel> php /tmp/more-alerts/tests/more.php   (the extension has to be installed)
declare(strict_types=1);

use Alerts\Beat;
use Alerts\Carrier;
use Alerts\Limits;
use Alerts\Monitor;
use Alerts\Open;
use Alerts\Place;
use Alerts\Post;
use Alerts\Rule;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;

require __DIR__.'/stand.php';

Queue::fake();
$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$at = "/api/client/servers/$server->uuid/extensions/alerts";
$add = fn (string $kind, array $more = []) => ask($user, 'POST', "$at/places", ['kind' => $kind, 'name' => "more $kind", 'language' => 'en', 'zone' => 'UTC'] + $more);
$token = '123456789:'.str_repeat('Ab1_-', 7);
$settings = new ExtensionSettings('alerts');
$before = $settings->all();
DB::beginTransaction();
try {
    installed(false);
    foreach ([Rule::class, Place::class] as $class) {
        $class::query()->where('server_id', $server->id)->delete();
    }
    Monitor::query()->whereKey($server->id)->delete();
    cache()->flush();

    // What is typed.
    foreach ([['telegram', ['token' => 'nonsense', 'chat' => '-100123']], ['telegram', ['token' => $token, 'chat' => 'a b']], ['telegram', ['url' => 'https://api.telegram.org/x']],
        ['ntfy', ['url' => 'https://ntfy.sh']], ['ntfy', ['url' => 'http://ntfy.sh/topic']], ['ntfy', ['url' => 'https://ntfy.sh/a?x=1']], ['ntfy', ['url' => 'https://ntfy.sh/topic', 'token' => "a\r\nb c"]],
        ['ntfy', ['url' => 'https://127.0.0.1/topic']], ['slack', ['url' => 'https://10.0.0.1/services/x']]] as [$kind, $more]) {
        is("refused: $kind ".json_encode($more), 422, $add($kind, $more)[0]);
    }

    [$status, $telegram] = $add('telegram', ['token' => $token, 'chat' => '-1001234567890']);
    is('a Telegram place', [201, 'api.telegram.org'], [$status, $telegram['host'] ?? null]);
    [$status, $ntfy] = $add('ntfy', ['url' => 'https://ntfy.sh/byteprint-topic', 'token' => 'tk_secret']);
    is('a ntfy place', [201, 'ntfy.sh'], [$status, $ntfy['host'] ?? null]);
    [$status, $slack] = $add('slack', ['url' => 'https://hooks.slack.com/services/T000/B000/abcdefghij']);
    is('a Slack place', [201, 'hooks.slack.com'], [$status, $slack['host'] ?? null]);
    $all = json_encode(ask($user, 'GET', $at)[1]);
    foreach ([$token, 'tk_secret', 'byteprint-topic', '/services/T000', '1001234567890'] as $secret) {
        is("never answered: $secret", false, str_contains($all, $secret));
    }
    $raw = json_encode(DB::table('alertx_places')->where('server_id', $server->id)->pluck('secret'));
    is('kept encrypted', false, str_contains($raw, 'tk_secret') || str_contains($raw, 'telegram'));

    // What goes out.
    $send = function (array $made, int $status = 200, mixed $body = ['ok' => true]) use ($server): array {
        $place = Place::query()->findOrFail($made['id']);
        $post = Post::query()->create(['place_id' => $place->id, 'server_id' => $server->id, 'owner_id' => $server->owner_id, 'kind' => 'stop', 'test' => false, 'urgent' => false, 'due_at' => now(), 'first_at' => now(), 'last_at' => now(),
            'parts' => ['s'.$server->id => ['name' => '@everyone <!channel> **x**', 'link' => "/server/$server->uuidShort", 'count' => 1, 'first' => time(), 'last' => time(), 'values' => []]]]);
        $sent = null;
        Http::swap(new Illuminate\Http\Client\Factory);
        Http::fake(function (Sent $request) use (&$sent, $status, $body) {
            $sent = $request;

            return Http::response($body, $status);
        });
        $answer = Carrier::take($place, $post);

        return [$answer, $sent];
    };
    [$answer, $sent] = $send($telegram);
    is('Telegram: where', "https://api.telegram.org/bot$token/sendMessage", $sent?->url());
    is('Telegram: chat, plain text, taken', ['-1001234567890', false, true], [$sent['chat_id'] ?? null, isset($sent['parse_mode']), $answer->good]);
    is('Telegram: nobody is called', false, str_contains((string) ($sent['text'] ?? ''), '@everyone'));
    [$answer] = $send($telegram, 429, ['ok' => false, 'parameters' => ['retry_after' => 17]]);
    is('Telegram: the wait it asks for', ['busy', 17], [$answer->note, $answer->wait]);
    [$answer] = $send($telegram, 400, ['ok' => false]);
    is('Telegram: a wrong chat is not tried again', [false, true], [$answer->good, $answer->final]);
    [$answer, $sent] = $send($ntfy);
    is('ntfy: the server, the topic in the message', ['https://ntfy.sh/', 'byteprint-topic', 'Bearer tk_secret', true], [$sent?->url(), $sent['topic'] ?? null, $sent?->header('Authorization')[0] ?? null, $answer->good]);
    [$answer, $sent] = $send($slack, 200, 'ok');
    is('Slack: taken', true, $answer->good);
    is('Slack: no call and no tag of its own', false, str_contains((string) ($sent['text'] ?? ''), '<!channel>') || str_contains((string) ($sent['text'] ?? ''), '@everyone'));
    [$answer] = $send($slack, 404, 'no_team');
    is('gone is gone', 'gone', $answer->note);

    // Changing: nothing filled keeps everything; an address anew takes no old token with it.
    is('kept', 200, ask($user, 'PUT', "$at/places/{$ntfy['id']}", ['name' => 'renamed'])[0]);
    is('kept: the token', 'tk_secret', Place::query()->findOrFail($ntfy['id'])->secret['token'] ?? null);
    is('a new address', 200, ask($user, 'PUT', "$at/places/{$ntfy['id']}", ['url' => 'https://ntfy.sh/other-topic'])[0]);
    is('a new address: the old token is gone', [null, 'other-topic'], [Place::query()->findOrFail($ntfy['id'])->secret['token'] ?? null, Place::query()->findOrFail($ntfy['id'])->secret['topic']]);
    is('a new chat alone is not enough', 422, ask($user, 'PUT', "$at/places/{$telegram['id']}", ['chat' => '5'])[0]);

    // Where the owner of the panel does not allow any address, only the services themselves.
    $settings->set('kinds', ['mail', 'ntfy', 'slack']);
    Limits::read();
    cache()->flush();
    is('not allowed: Telegram', 422, $add('telegram', ['token' => $token, 'chat' => '1'])[0]);
    is('not allowed: an own ntfy', 422, $add('ntfy', ['url' => 'https://example.com/topic'])[0]);
    is('not allowed: an own Slack-like', 422, $add('slack', ['url' => 'https://example.com/hook'])[0]);
    is('not allowed: a monitor', 422, ask($user, 'PUT', "$at/monitor", ['url' => 'https://example.com/push/abc'])[0]);
    $settings->forget('kinds');
    Limits::read();
    cache()->flush();

    // The monitor.
    is('monitor: private network', 422, ask($user, 'PUT', "$at/monitor", ['url' => 'https://192.168.1.1/push'])[0]);
    [$status, $monitor] = ask($user, 'PUT', "$at/monitor", ['url' => 'https://example.com/api/push/KEY123?status=up&msg=OK']);
    is('monitor: set', [200, 'example.com', null], [$status, $monitor['host'] ?? null, $monitor['good']]);
    is('monitor: the address is never answered', false, str_contains(json_encode(ask($user, 'GET', $at)[1]), 'KEY123'));
    $stranger = User::query()->where('root_admin', false)->whereKeyNot($server->owner_id)->first();
    if ($stranger === null) {
        echo "monitor: a stranger was not tried, there is no second person\n";
    } else {
        is('monitor: a stranger', 404, ask($stranger, 'PUT', "$at/monitor", ['url' => 'https://example.com/x'])[0]);
    }
    $called = [];
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(function (Sent $request) use (&$called) {
        $called[] = $request->method().' '.$request->url();

        return Http::response(['ok' => true]);
    });
    (new Beat([$server->id]))->handle();
    is('monitor: called as given', [['GET https://example.com/api/push/KEY123?status=up&msg=OK'], true], [$called, Monitor::query()->findOrFail($server->id)->good]);
    // Three silent answers in a row, and it is left alone for a while; the worker of the panel is there for everybody.
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(fn () => Http::response('no', 500));
    foreach (range(1, 3) as $time) {
        is("monitor: not left alone before the third, $time", false, cache()->has("alerts:beat:rest:$server->id"));
        (new Beat([$server->id]))->handle();
    }
    is('monitor: then it is', [true, false], [cache()->has("alerts:beat:rest:$server->id"), Monitor::query()->findOrFail($server->id)->good]);
    cache()->forget("alerts:beat:rest:$server->id");
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(function (Sent $request) use (&$called) {
        $called[] = $request->method().' '.$request->url();

        return Http::response(['ok' => true]);
    });
    Monitor::query()->whereKey($server->id)->toBase()->update(['owner_id' => $server->owner_id + 999]);
    $called = [];
    (new Beat([$server->id]))->handle();
    is('monitor: a new owner of the server stops it', [], $called);
    is('monitor: removed', 204, ask($user, 'DELETE', "$at/monitor")[0]);

    // What stands above the console.
    $rule = fn (string $kind, bool $on = true) => Rule::query()->create(['server_id' => $server->id, 'kind' => $kind, 'options' => [], 'again' => true, 'urgent' => false, 'on' => $on, 'user_name' => $user->username, 'armed_at' => now()]);
    DB::table('alertx_servers')->where('server_id', $server->id)->delete();
    $memory = $rule('memory');
    $rule('crash');
    is('nothing open', [], Open::of($user, $server));
    DB::table('alertx_open')->insert(['rule_id' => $memory->id, 'about' => "s$server->id", 'since' => 1000, 'active' => true]);
    DB::table('alertx_servers')->insert(['server_id' => $server->id, 'out_said' => false, 'bad' => 'crash', 'bad_at' => 2000]);
    is('open', [['kind' => 'memory', 'since' => 1000], ['kind' => 'crash', 'since' => 2000]], Open::of($user, $server));
    Rule::query()->whereKey($memory->id)->update(['on' => false]);
    is('a switched off alert says nothing', [['kind' => 'crash', 'since' => 2000]], Open::of($user, $server));
    if ($stranger !== null) {
        is('a stranger sees nothing', null, Open::of($stranger, $server));
    }
} finally {
    DB::rollBack();
    array_map($settings->forget(...), array_keys((new ExtensionSettings('alerts'))->all()));
    $settings->setMany($before);
}
done();
