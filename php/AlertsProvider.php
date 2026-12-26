<?php

declare(strict_types=1);

namespace Alerts;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class AlertsProvider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionTranslations();
        $this->loadExtensionViews();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $say = fn (string $key): string => (string) trans("ext-alerts::settings.$key");
        $this->registerPermissions($say('rights'), ['view' => $say('right_view'), 'manage' => $say('right_manage')]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('kinds', 'kinds', Limits::PLACES)->multiselect(array_map(fn (string $one): array => ['value' => $one, 'label' => $say("kind_$one")], Limits::PLACES))->label($say('kinds'))->help($say('kinds_help')),
            Setting::make('rules', 'rules', 30, ['integer', 'between:1,200'])->field('number')->label($say('rules'))->help($say('rules_help')),
            Setting::make('places', 'places', 10, ['integer', 'between:1,50'])->field('number')->label($say('places'))->help($say('places_help')),
            Setting::make('most', 'most', 30, ['integer', 'between:1,200'])->field('number')->label($say('most'))->help($say('most_help')),
            Setting::make('all', 'all', 1000, ['integer', 'between:1,100000'])->field('number')->label($say('all'))->help($say('all_help')),
            Setting::make('ports', 'ports', [])->list(['integer', 'between:1,65535'], 20)->label($say('ports'))->help($say('ports_help')),
            Setting::make('days', 'days', 30, ['integer', 'between:1,365'])->field('number')->label($say('days'))->help($say('days_help')),
        ]));
        // Above the console: what is open right now, said along with the server so that nothing is asked.
        Along::with('alerts', function ($user, $server): ?array {
            Limits::read();
            $open = Open::of($user, $server);

            return $open === null || $open === [] ? null : ['open' => $open];
        });
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        $this->listenToServerOperations(Panel::operation(...));
        $this->registerSchedule(function (Schedule $schedule): void {
            // What is due goes first and never waits for a node.
            $schedule->call(Send::wake(...))->everyMinute()->when(Send::waits(...))->name('alerts:send')->withoutOverlapping(5);
            $schedule->call(Panel::read(...))->everyMinute()->when(Panel::waits(...))->name('alerts:panel')->withoutOverlapping(5);
            $schedule->call(Beat::all(...))->everyMinute()->when(Beat::waits(...))->name('alerts:beat')->withoutOverlapping(5);
            $schedule->call(Look::now(...))->everyMinute()->when(Look::waits(...))->name('alerts:look')->withoutOverlapping(5);
            $schedule->call(self::tidy(...))->dailyAt('04:40')->name('alerts:tidy')->withoutOverlapping(60);
        });
        // The panel forgets settings by itself when an extension is removed, but not tables. By then the files are gone, so nothing of them is used here.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'alerts') {
                foreach (['monitors', 'marks', 'nodes', 'servers', 'open', 'posts', 'events', 'rule_place', 'rules', 'places'] as $table) {
                    Schema::dropIfExists("alertx_$table");
                }
                DB::table('migrations')->where('migration', 'like', '%_create_alertx_%')->delete();
            }
        });
    }

    /** Every night: what is too old. */
    public static function tidy(): void
    {
        Limits::read();
        Post::query()->whereIn('state', ['sent', 'failed', 'dropped'])->where('last_at', '<', now()->subDays(Limits::days()))->delete();
        DB::table('alertx_events')->where('at', '<', now()->subDays(3))->delete();
        if (! Rule::query()->where('on', true)->whereNull('server_id')->whereIn('kind', [...Kinds::STATES, ...Kinds::MEASURES])->exists()) {
            DB::table('alertx_servers')->whereNotIn('server_id', Rule::query()->where('on', true)->whereNotNull('server_id')->whereIn('kind', [...Kinds::STATES, ...Kinds::MEASURES])->select('server_id'))->delete();
        }
    }
}
