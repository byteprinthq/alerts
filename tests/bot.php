<?php

// With the real Zrzur Bot: what it takes into its queue and how it words it, and when it speaks instead of Alerts. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-alerts && docker exec <panel> php /tmp/wire-alerts/tests/bot.php   (Alerts and Zrzur Bot installed and set up)
declare(strict_types=1);

use Alerts\Bots;
use Alerts\Zrzur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Pterodactyl\Models\Server;
use ZrzurBot\Entry;
use ZrzurBot\Link;
use ZrzurBot\Post;
use ZrzurBot\Prefs;
use ZrzurBot\ToPerson;

require __DIR__.'/stand.php';

Queue::fake();
$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$url = url("/server/$server->uuidShort");
config(['cache.default' => 'array']);
DB::beginTransaction();
try {
    installed(false);
    // A bot that was never set up takes nothing. Made-up sign-in values for the time of this test, rolled back with the rest.
    if (! ZrzurBot\Bot::ready()) {
        foreach (['token' => 'wire-test-token', 'bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA'] as $key => $value) {
            ZrzurBot\Bot::settings()->set($key, $value);
        }
    }
    is('the bot is there', true, Bots::present());
    Link::query()->where('user_id', $user->id)->delete();
    Prefs::query()->whereKey($user->id)->delete();
    is('not connected: false, send as before', false, Zrzur::person($user, 'crash', ['server' => $server->name], $url));
    Link::query()->forceCreate(['user_id' => $user->id, 'zrzur_id' => '01WIRE0000000000000000TEST', 'name' => 'wire']);
    Prefs::query()->forceCreate(['user_id' => $user->id, 'chosen_at' => now(), 'choices' => []]);
    Entry::query()->where('user_id', $user->id)->delete();
    foreach (['message' => ['title' => 'wire title', 'details' => 'wire details'], 'crash' => ['server' => 'wire server'], 'offline' => ['server' => 'wire server'], 'memory' => ['server' => 'wire server'], 'disk' => ['server' => 'wire server'], 'install_failed' => ['server' => 'wire server']] as $kind => $words) {
        is("$kind is taken", true, Zrzur::person($user, $kind, $words, $url));
        $entry = Entry::query()->where('user_id', $user->id)->where('event', "alerts.$kind")->first();
        foreach (['en', 'ar', 'zh-Hans'] as $language) {
            $text = $entry === null ? '' : ToPerson::message($entry, $language)['content'];
            is("$kind has its words in $language", true, str_contains($text, $kind === 'message' ? 'wire details' : 'wire server') && ! str_contains($text, ':server'));
        }
    }
    Post::query()->where('server_id', $server->id)->delete();
    is('no card: the bot says nothing about a crash', false, Bots::says('crash', $server, $user));
    Post::query()->forceCreate(['server_id' => $server->id, 'channel_id' => '01WIRE0000000000000000CHAN', 'card' => true, 'address' => false, 'alerts' => ['down']]);
    is('a live card: the bot speaks', true, Bots::says('crash', $server, $user));
    is('a failed backup is the bot’s', true, Bots::says('backup_failed', $server, $user));
    is('a full disk is not', false, Bots::says('disk', $server, $user));
    Prefs::query()->whereKey($user->id)->update(['choices' => json_encode(['zrzurbot.server_crashed' => ['zrzur' => false]])]);
    is('switched off at the bot: Alerts speaks', false, Bots::says('crash', $server, $user));
} finally {
    DB::rollBack();
}
done();
