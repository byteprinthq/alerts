<?php

// With Plans and without: docker cp . <panel>:/tmp/wire-alerts && docker exec <panel> php /tmp/wire-alerts/tests/plans.php
// On the first server of the panel, as its owner. Everything is rolled back; where the extension is not installed its tables are made and dropped.
// Nothing reaches the queue.
declare(strict_types=1);

use Alerts\Limits;
use Alerts\Place;
use Alerts\Post;
use Alerts\Rule;
use Alerts\Send;
use Alerts\Tell;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Plans\Plans;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';

$made = ! Schema::hasTable('alertx_places');
if ($made) {
    $migrations = array_map(fn (string $file): object => require $file, glob(__DIR__.'/../database/migrations/*.php'));
    array_walk($migrations, fn (object $one) => $one->up());
}
Queue::fake();
$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$at = "/api/client/servers/$server->uuid/extensions/alerts";
$add = fn () => ask($user, 'POST', "$at/places", ['kind' => 'mail', 'name' => 'wire two', 'language' => 'en', 'zone' => 'UTC']);

// Two at once, as two processes: only one of them gets the last place.
if (($argv[1] ?? '') === 'one') {
    installed(true);
    Plans::$limits = ['places' => (int) $argv[3]];
    time_sleep_until(max((float) $argv[2], microtime(true) + 0.01));
    [$status, $said] = $add();
    echo $status, ' ', $said['stop'] ?? $said['errors'][0]['code'] ?? '';
    exit;
}
$before = Place::query()->where('server_id', $server->id)->count();
$both = twice(__FILE__, [$before + 1]);
sort($both);
is('two at once: one added, one refused', ['201', '409'], array_map(fn (string $one): string => substr($one, 0, 3), $both));
is('two at once: one more', $before + 1, Place::query()->where('server_id', $server->id)->count());
Place::query()->where('server_id', $server->id)->where('name', 'wire two')->delete();
DB::table('activity_logs')->where('event', 'server:alerts.place-create')->where('properties', 'like', '%wire two%')->delete();

DB::beginTransaction();
try {
    Limits::read();
    $set = Limits::places();
    Plans::$open = false;
    Plans::$limits = ['places' => 0, 'kinds' => []];
    installed(false);
    is('without Plans: the settings', [$set, Limits::kinds()], [Limits::placesOf($server), Limits::kindsOf($server)]);

    installed(true);
    Plans::$open = true;
    Plans::$limits = [];
    is('plan defaults change nothing', [$set, Limits::kinds()], [Limits::placesOf($server), Limits::kindsOf($server)]);
    Plans::$limits = ['places' => 1, 'kinds' => ['mail']];
    is('the plan is stricter', [1, ['mail']], [Limits::placesOf($server), Limits::kindsOf($server)]);
    is('the page of the panel owner is not touched', $set, Limits::placesOf(null));

    $place = Place::query()->create(['server_id' => $server->id, 'owner_id' => $server->owner_id, 'user_id' => $user->id, 'user_name' => $user->username, 'kind' => 'mail', 'name' => 'wire', 'language' => 'en', 'zone' => 'UTC', 'together' => 5, 'most' => 5]);
    $rule = Rule::query()->create(['server_id' => $server->id, 'kind' => 'start', 'options' => [], 'again' => false, 'urgent' => false, 'on' => true, 'user_name' => $user->username, 'armed_at' => now()->subMinute()]);
    $rule->places()->sync([$place->id]);
    Plans::$limits = ['places' => 1];
    is('limit lowered below what exists: the place keeps hearing', [$place->id], Tell::that('start', $server, [], 'wire:1'));
    Plans::$limits = [];
    Plans::$open = false;
    is('closed: nothing is told', [], Tell::that('start', $server, [], 'wire:2'));
    // What was waiting already is not sent.
    $waiting = Post::query()->where('place_id', $place->id)->where('state', 'waiting')->first();
    Post::query()->whereKey($waiting?->id)->toBase()->update(['due_at' => now()->subMinute()]);
    (new Send($place->id))->handle();
    is('closed: the queued message is dropped', ['dropped', 'plan'], [$waiting?->fresh()->state, $waiting?->fresh()->note]);
} finally {
    DB::rollBack();
    if ($made) {
        foreach (array_reverse($migrations) as $one) {
            $one->down();
        }
    }
}
done();
