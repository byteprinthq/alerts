<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Where to: a channel, an address or the mail of a person.
 *
 * @property int $id
 * @property int|null $server_id null: it belongs to the owner of the panel
 * @property int|null $owner_id who owned the server when it was made
 * @property int|null $user_id
 * @property string $user_name
 * @property string $name
 * @property string $kind zrzur, web or mail
 * @property array{url?: string, key?: string}|null $secret
 * @property string|null $host
 * @property string $language
 * @property string $zone
 * @property array{from: string, to: string}|null $quiet
 * @property int $together minutes
 * @property int $most messages in an hour
 * @property int $failures tries in a row that did not work
 * @property string|null $note why it was paused
 * @property CarbonImmutable|null $paused_at
 * @property Server|null $server
 * @property User|null $user
 */
final class Place extends Model
{
    protected $table = 'alertx_places';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected $attributes = ['failures' => 0];

    protected function casts(): array
    {
        return ['secret' => 'encrypted:array', 'quiet' => 'array', 'paused_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Why nothing may be sent here, and nothing about this kind; null when all is well. */
    public function stops(?string $kind = null): ?string
    {
        if ($this->server_id !== null && $this->server?->owner_id !== $this->owner_id) {
            return 'owner';
        }
        if ($this->user === null) {
            return 'person';
        }
        if ($this->server_id === null ? ! $this->user->root_admin : ! $this->user->can('ext.alerts.view', $this->server)) {
            return 'access';
        }
        // Closed by the extension Plans: what waits for the server's own places is not sent any more.
        if ($this->server_id !== null && ! Allowed::open($this->server)) {
            return 'plan';
        }
        if (! in_array($this->kind, Limits::kinds(), true)) {
            return 'kind';
        }
        if ($this->paused_at !== null) {
            return 'paused';
        }
        $right = $kind === null ? null : Kinds::right($kind);

        return $right !== null && $this->server_id !== null && ! $this->user->can($right, $this->server) ? 'right' : null;
    }

    /** A private message of the extension Zrzur Bot: of the kind Zrzur, without any address. */
    public function bot(): bool
    {
        return $this->kind === 'zrzur' && ! isset($this->secret['url']);
    }

    /** It belongs to one person: their mail, or their own chat with the bot. */
    public function personal(): bool
    {
        return $this->kind === 'mail' || $this->bot();
    }

    /** Whoever gave the address, and with it the key. */
    public function keyBy(): int
    {
        return $this->secret['by'] ?? $this->user_id;
    }

    public function keyFor(User $reader): bool
    {
        return isset($this->secret['key']) && ($this->keyBy() === $reader->id || $this->server_id !== null && $this->server?->owner_id === $reader->id);
    }

    /** An address somebody typed, and not one of the two services: what it answers says something about somebody else's network. */
    public function strange(): bool
    {
        return match ($this->kind) {
            'web' => true,
            'zrzur' => ! $this->bot() && $this->host !== 'api.zrzur.com',
            'ntfy' => $this->host !== 'ntfy.sh',
            'slack' => $this->host !== 'hooks.slack.com',
            default => false,
        };
    }

    /** Zrzur lets a webhook change its own messages. */
    public function edits(): bool
    {
        return $this->kind === 'zrzur' && ! $this->bot();
    }

    /** When the quiet hours that are now end; null when it is not quiet. */
    public function quietUntil(CarbonImmutable $now): ?CarbonImmutable
    {
        if ($this->quiet === null) {
            return null;
        }
        $here = $now->setTimezone($this->zone);
        $time = $here->format('H:i');
        ['from' => $from, 'to' => $to] = $this->quiet;
        if (! ($from < $to ? $time >= $from && $time < $to : $time >= $from || $time < $to)) {
            return null;
        }
        $end = $here->setTimeFromTimeString($to);

        return ($end->lte($here) ? $here->addDay()->setTimeFromTimeString($to) : $end)->setTimezone($now->getTimezone());
    }

    /** @return array<string, mixed> without the address, which is a secret */
    public function shown(User $reader): array
    {
        $stops = $this->stops();
        // The places of a former owner are nobody else's business.
        $strange = $stops === 'owner';

        return [
            'id' => $this->id, 'kind' => $this->kind, 'bot' => $this->bot(), 'name' => $strange ? null : $this->name, 'host' => $strange ? null : $this->host, 'by' => $strange ? null : $this->user_name, 'mine' => $this->user_id === $reader->id,
            'language' => $this->language, 'zone' => $this->zone, 'quiet' => $this->quiet, 'together' => $this->together, 'most' => $this->most,
            'stops' => $stops, 'note' => $stops === 'paused' ? $this->note : null, 'signed' => isset($this->secret['key']), 'key' => ! $strange && $this->keyFor($reader),
        ];
    }
}
