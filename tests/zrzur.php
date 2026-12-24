<?php

// With a stand-in for Zrzur Bot (the real one: tests/bot.php). Everything is rolled back, nothing reaches the queue or a mail server.
// docker cp . <panel>:/tmp/wire-alerts && docker exec <panel> php /tmp/wire-alerts/tests/zrzur.php   (the extension has to be installed)
declare(strict_types=1);

namespace Alerts {
    final class Zrzur
    {
        /** @var list<array{int, string}> who was told what */
        public static array $told = [];

        public static bool $takes = true;

        public static function person(mixed $user, string $kind, array $words, ?string $url = null, array $actions = []): bool
        {
            self::$told[] = [$user->id, $kind];

            return self::$takes;
        }
    }

    final class Bots
    {
        public static bool $there = true;

        /** @var list<string> the kinds the bot tells the owner itself */
        public static array $own = [];

        public static function present(): bool
        {
            return self::$there;
        }

        public static function says(string $kind, mixed $server, mixed $user): bool
        {
            return $server->owner_id === $user->id && in_array($kind, self::$own, true);
        }
    }
}

namespace {
    use Alerts\Bots;
    use Alerts\Carrier;
    use Alerts\Place;
    use Alerts\Post;
    use Alerts\Rule;
    use Alerts\Tell;
    use Alerts\Zrzur;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Notification;
    use Illuminate\Support\Facades\Queue;
    use Pterodactyl\Models\Server;

    require __DIR__.'/stand.php';

    Queue::fake();
    Notification::fake();
    $server = Server::query()->orderBy('id')->firstOrFail();
    $user = $server->user;
    $at = "/api/client/servers/$server->uuid/extensions/alerts";
    $add = fn (string $kind, array $more = []) => ask($user, 'POST', "$at/places", ['kind' => $kind, 'name' => 'wire bot', 'language' => 'en', 'zone' => 'UTC'] + $more);
    $forget = fn () => array_map(fn (string $kind) => Cache::forget("alerts:owner:$server->id:$kind"), ['crash', 'offline', 'memory', 'disk', 'install_failed']);
    DB::beginTransaction();
    try {
        installed(false);
        Rule::query()->where('server_id', $server->id)->delete();
        Place::query()->where('server_id', $server->id)->delete();

        Bots::$there = false;
        is('without the bot an address is asked for', 422, $add('zrzur')[0]);
        Bots::$there = true;
        [$status, $made] = $add('zrzur');
        is('with the bot none is needed', [201, true, null], [$status, $made['bot'] ?? null, $made['host'] ?? null]);
        is('only once for each person', 409, $add('zrzur')[0]);
        $place = Place::query()->findOrFail($made['id']);
        is('a chat cannot be changed later', false, $place->edits());

        $post = Post::query()->create(['place_id' => $place->id, 'server_id' => $server->id, 'owner_id' => $server->owner_id, 'kind' => 'stop', 'test' => false, 'due_at' => now(), 'first_at' => now(), 'last_at' => now(),
            'parts' => ['s'.$server->id => ['name' => $server->name, 'link' => "/server/$server->uuidShort", 'count' => 1, 'first' => time(), 'last' => time(), 'values' => []]]]);
        Zrzur::$told = [];
        is('a message goes to the bot', [true, [[$user->id, 'message']]], [Carrier::take($place, $post)->good, Zrzur::$told]);
        is('no mail of our own', 0, count(Notification::sentNotifications()));
        Zrzur::$takes = false;
        is('not connected: by mail', true, Carrier::take($place, $post)->good);
        is('the mail went', 1, Notification::sent($user, Alerts\Letter::class)->count());
        Zrzur::$takes = true;

        // The owner, when an alert of the server fires into another place.
        $mail = Place::query()->create(['server_id' => $server->id, 'owner_id' => $server->owner_id, 'user_id' => $user->id, 'user_name' => $user->username, 'kind' => 'mail', 'name' => 'wire mail', 'language' => 'en', 'zone' => 'UTC', 'together' => 0, 'most' => 20]);
        $rule = Rule::query()->create(['server_id' => $server->id, 'kind' => 'crash', 'options' => [], 'again' => false, 'urgent' => false, 'on' => true, 'user_name' => $user->username, 'armed_at' => now()->subMinute()]);
        $rule->places()->sync([$mail->id]);
        $crash = fn () => Tell::that('crash', $server, [], 'wire:'.bin2hex(random_bytes(6)));
        $forget();
        Zrzur::$told = [];
        $crash();
        $crash();
        is('the owner is told once, not at every crash', [[$user->id, 'crash']], Zrzur::$told);
        $forget();
        Zrzur::$told = [];
        Bots::$own = ['crash'];
        $crash();
        is('where the bot tells it itself, Alerts does not', [], Zrzur::$told);

        // The owner's own chat is a place of this alert: one of the two speaks.
        $rule->places()->sync([$place->id]);
        Post::query()->where('place_id', $place->id)->delete();
        $crash();
        is('the bot speaks: nothing for the chat', 0, Post::query()->where('place_id', $place->id)->count());
        Bots::$own = [];
        $forget();
        Zrzur::$told = [];
        $crash();
        is('else the chat gets it, and only it', [1, []], [Post::query()->where('place_id', $place->id)->count(), Zrzur::$told]);
        Bots::$there = false;
        $rule->places()->sync([$mail->id]);
        $forget();
        $crash();
        is('without the bot nobody is asked', [], Zrzur::$told);
    } finally {
        DB::rollBack();
        $forget();
    }
    done();
}
