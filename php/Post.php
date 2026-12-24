<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/**
 * One message to one place. While it waits, more of the same is added to it instead of making a second one.
 *
 * @property int $id
 * @property int $place_id
 * @property int|null $server_id
 * @property int|null $owner_id who owned the server then: only they read it
 * @property string $kind
 * @property bool $good it is about "good again"
 * @property bool $test
 * @property bool $urgent
 * @property array<string, array{name: string, link: string, count: int, first: int, last: int, values: array<string, mixed>}> $parts by server ("s12") or node ("n3")
 * @property string $state waiting, busy, sent, failed or dropped
 * @property string|null $note
 * @property int|null $code
 * @property int $tries
 * @property string|null $remote
 * @property bool $dirty its count at the place is out of date
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $busy_at
 * @property CarbonImmutable $first_at
 * @property CarbonImmutable $last_at
 * @property CarbonImmutable|null $sent_at
 */
final class Post extends Model
{
    public $timestamps = false;

    protected $table = 'alertx_posts';

    protected $guarded = [];

    protected $hidden = ['remote'];

    protected $attributes = ['good' => false, 'test' => false, 'urgent' => false, 'tries' => 0, 'dirty' => false, 'state' => 'waiting'];

    protected function casts(): array
    {
        return [
            'good' => 'boolean', 'test' => 'boolean', 'urgent' => 'boolean', 'dirty' => 'boolean', 'parts' => 'array', 'remote' => 'encrypted',
            'due_at' => 'immutable_datetime', 'busy_at' => 'immutable_datetime', 'first_at' => 'immutable_datetime', 'last_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Place, $this> */
    public function place(): BelongsTo
    {
        return $this->belongsTo(Place::class);
    }

    /** What an address of somebody's own answered is only for the owner of the panel: with it, people could look around in networks of others. @return array<string, mixed> */
    public function shown(?Place $place, User $reader): array
    {
        $less = ! $reader->root_admin && $place?->strange() !== false && $this->state !== 'sent' && in_array($this->note, Carrier::ANSWERS, true);

        return [
            'id' => $this->id, 'place' => $this->place_id, 'kind' => $this->kind, 'good' => $this->good, 'test' => $this->test, 'state' => $this->state, 'note' => $less ? 'unexpected' : $this->note, 'code' => $less ? null : $this->code, 'tries' => $this->tries,
            'parts' => array_values($this->parts), 'due' => $this->due_at?->toAtomString(), 'sent' => $this->sent_at?->toAtomString(), 'first' => $this->first_at->toAtomString(), 'last' => $this->last_at->toAtomString(),
        ];
    }
}
