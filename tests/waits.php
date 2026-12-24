<?php

// What the scheduler asks every minute: nothing to do costs one query and starts nothing. Everything is rolled back.
// docker cp . <panel>:/tmp/wire-alerts && docker exec <panel> php /tmp/wire-alerts/tests/waits.php   (the extension has to be installed)
declare(strict_types=1);

use Alerts\Look;
use Alerts\Panel;
use Alerts\Place;
use Alerts\Post;
use Alerts\Rule;
use Alerts\Send;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

require __DIR__.'/stand.php';

$server = Server::query()->orderBy('id')->firstOrFail();
$user = $server->user;
$queries = 0;
DB::listen(function () use (&$queries): void {
    $queries++;
});
/** @return array{bool, int} the answer and the queries it cost */
$ask = function (Closure $waits) use (&$queries): array {
    $queries = 0;

    return [$waits(), $queries];
};

DB::beginTransaction();
try {
    Post::query()->delete();
    Rule::query()->delete();
    Place::query()->delete();
    foreach (['send' => Send::waits(...), 'panel' => Panel::waits(...), 'look' => Look::waits(...)] as $name => $waits) {
        is("nothing set up: $name", [false, 1], $ask($waits));
    }
    $place = Place::query()->create(['server_id' => $server->id, 'owner_id' => $server->owner_id, 'user_id' => $user->id, 'user_name' => $user->username, 'kind' => 'mail', 'name' => 'wire', 'language' => 'en', 'zone' => 'UTC', 'together' => 5, 'most' => 5]);
    foreach (['start', 'files_deleted'] as $kind) {
        Rule::query()->create(['server_id' => $server->id, 'kind' => $kind, 'options' => [], 'again' => false, 'urgent' => false, 'on' => true, 'user_name' => $user->username, 'armed_at' => now()])->places()->sync([$place->id]);
    }
    is('an alert that watches', true, Look::waits());
    is('an alert that reads the log', true, Panel::waits());
    Post::query()->create(['place_id' => $place->id, 'server_id' => $server->id, 'owner_id' => $server->owner_id, 'kind' => 'start', 'test' => false, 'due_at' => now(), 'first_at' => now(), 'last_at' => now(), 'parts' => []]);
    is('a message that waits', true, Send::waits());
} finally {
    DB::rollBack();
}
done();
