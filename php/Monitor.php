<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * The push address an uptime monitor gave for one server.
 *
 * @property int $server_id
 * @property int $owner_id who owned the server when it was given
 * @property int|null $user_id who gave it
 * @property string $user_name
 * @property array{url: string} $secret
 * @property string $host
 * @property CarbonImmutable|null $called_at
 * @property bool|null $good whether the last call was taken
 * @property Server|null $server
 * @property User|null $user
 */
final class Monitor extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'alertx_monitors';

    protected $primaryKey = 'server_id';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted:array', 'called_at' => 'immutable_datetime', 'good' => 'boolean'];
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

    /** Why the address is not called; asked again before every call. */
    public function stops(): ?string
    {
        return match (true) {
            $this->server === null || $this->server->owner_id !== $this->owner_id => 'owner',
            $this->user === null => 'person',
            ! $this->user->can('ext.alerts.manage', $this->server) => 'access',
            ! Allowed::open($this->server) => 'plan',
            ! in_array('web', Limits::kindsOf($this->server), true) => 'kind',
            default => null,
        };
    }

    /** @return array{host: string, by: string|null, called: string|null, good: bool|null, stops: string|null} never the address: it carries its key */
    public function shown(): array
    {
        // Who that was is not the business of a new owner of the server.
        $strange = $this->stops() === 'owner';

        return ['host' => $this->host, 'by' => $strange ? null : $this->user_name, 'called' => $this->called_at?->toAtomString(), 'good' => $this->good, 'stops' => $this->stops()];
    }
}
