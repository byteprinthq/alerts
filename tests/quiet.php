<?php

// What runs on the schedule of the panel, and when: nothing while nothing is set up, the right job at the right minute once something is.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use.
declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

use Alerts\Place;
use Alerts\Round;
use Alerts\Rule;
use Illuminate\Bus\UniqueLock;

const PREFIX = 'alerts:';
const TABLES = ['alertx_rules', 'alertx_places', 'alertx_posts', 'alertx_monitors', 'alertx_open'];

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Starts the console of the panel, which is where extensions hand in their jobs.
$app->make(Kernel::class)->all();
Queue::fake();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$mine = fn () => collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX));
// What the schedule would do at this time: the jobs whose minute it is and whose question is answered with yes.
$runs = function (string $time) use ($app, $mine): array {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
    $names = $mine()->filter(fn (Job $one): bool => $one->isDue($app) && $one->filtersPass($app))->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    return $names;
};
// A row with only what the question looks at; the rest may stay empty.
$row = fn (string $table, array $with) => DB::table($table)->insert($with);
$times = ['00:00', '00:23', '00:37', '00:53', '04:50', '12:00', '12:01', '12:05', '12:37', '12:47', '12:53'];
$server = (int) DB::table('servers')->min('id');
$clear = function (): void {
    foreach (TABLES as $table) {
        DB::table($table)->delete();
    }
};

DB::statement("SET SESSION sql_mode = ''");
DB::statement('SET SESSION foreign_key_checks = 0');
DB::beginTransaction();
try {
    $clear();
    foreach ($times as $time) {
        $is("nothing set up, $time", [], $runs("2026-12-27 $time"));
    }

    $is('one job for every minute, one for the night', ['minute', 'tidy'], $mine()->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all());
    $release = fn () => (new UniqueLock(Cache::store()))->release(new Round);
    $place = Place::query()->create(['server_id' => $server, 'owner_id' => 1, 'user_id' => 1, 'user_name' => 'x', 'kind' => 'mail', 'name' => 'quiet', 'language' => 'en', 'zone' => 'UTC', 'together' => 5, 'most' => 5]);
    $is('a place alone', [], $runs('2026-12-27 12:01'));
    $rule = Rule::query()->create(['server_id' => $server, 'kind' => 'files_deleted', 'options' => [], 'again' => false, 'urgent' => false, 'on' => true, 'user_name' => 'x', 'armed_at' => now()]);
    $rule->places()->sync([$place->id]);
    $release();
    $is('an alert that reads the log: the minute runs', ['minute'], $runs('2026-12-27 12:01'));
    $minute = $mine()->first(fn (Job $one): bool => (string) $one->description === 'alerts:minute');
    $minute->run($app);
    $is('and no node is asked for it', 0, Queue::pushed(Round::class)->count());
    $rule->forceFill(['kind' => 'start'])->save();
    $minute->run($app);
    $minute->run($app);
    $is('an alert that asks nodes: one question in the queue', 1, Queue::pushed(Round::class)->count());
    $release();
    $clear();
    $row('alertx_monitors', ['server_id' => $server]);
    $is('an address that is called: the minute runs', ['minute'], $runs('2026-12-27 12:01'));
    $minute->run($app);
    $is('and it goes to the queue', 2, Queue::pushed(Round::class)->count());
    $release();
    $clear();

    // A node that does not answer: the schedule does not wait for it, and the job comes to an end.
    $node = (int) DB::table('servers')->where('id', $server)->value('node_id');
    DB::table('nodes')->where('id', $node)->update(['fqdn' => '10.255.255.1']);
    $rule = Rule::query()->create(['server_id' => $server, 'kind' => 'start', 'options' => [], 'again' => false, 'urgent' => false, 'on' => true, 'user_name' => 'x', 'armed_at' => now()]);
    $rule->places()->sync([Place::query()->create(['server_id' => $server, 'owner_id' => 1, 'user_id' => 1, 'user_name' => 'x', 'kind' => 'mail', 'name' => 'quiet', 'language' => 'en', 'zone' => 'UTC', 'together' => 5, 'most' => 5])->id]);
    $from = microtime(true);
    $minute->run($app);
    $is('the tick does not wait for a node that is away', true, microtime(true) - $from < 2);
    $from = microtime(true);
    (new Round)->handle();
    $is('and the job ends', true, microtime(true) - $from < 30);
    $is('nothing is concluded from it', 0, DB::table('alertx_posts')->count());
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
echo "$asked checked, ", $wrong === 0 ? 'all right' : "$wrong wrong", "\n";
exit($wrong === 0 ? 0 : 1);
