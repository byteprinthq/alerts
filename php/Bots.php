<?php

declare(strict_types=1);

namespace Alerts;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;

/** Living next to the extension Zrzur Bot: whether it is there, and what it tells a person by itself already, so that nobody hears a thing twice. */
final class Bots
{
    /** Its own message about the same thing. A crash it only sees where the server has a live card in a channel. */
    private const array OWN = ['crash' => 'server_crashed', 'backup_done' => 'backup_done', 'backup_failed' => 'backup_failed', 'installed' => 'server_installed', 'helper_added' => 'subuser_added'];

    public static function present(): bool
    {
        return rescue(fn (): bool => class_exists(\ZrzurBot\Hand::class) && app(ExtensionRepository::class)->enabled()->has('zrzurbot') && \ZrzurBot\Bot::ready(), false, false);
    }

    /** True when the bot sends this person its own message about this: then Alerts keeps quiet towards them. */
    public static function says(string $kind, Server $server, User $user): bool
    {
        $own = self::OWN[$kind] ?? null;
        if ($own === null || $server->owner_id !== $user->id || ! self::present()) {
            return false;
        }

        return rescue(function () use ($kind, $own, $server, $user): bool {
            if ($kind === 'crash' && ! \ZrzurBot\Post::query()->where('server_id', $server->id)->exists()) {
                return false;
            }
            $declared = \ZrzurBot\Kinds::all()["zrzurbot.$own"] ?? null;
            $chosen = \ZrzurBot\Prefs::for($user->id);

            return $declared !== null && $chosen->chosen_at !== null && \ZrzurBot\Who::of($user) !== null && $chosen->choice("zrzurbot.$own", $declared)[0];
        }, false, false);
    }
}
