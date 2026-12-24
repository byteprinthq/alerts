<?php

declare(strict_types=1);

namespace Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One alert: when this happens, tell these places.
 *
 * @property int $id
 * @property int|null $server_id null: every server and node of the panel
 * @property string $kind
 * @property array{minutes?: int, over?: int, gap?: int} $options
 * @property bool $again tell when it is good again
 * @property bool $urgent in quiet hours too
 * @property bool $on
 * @property string $user_name
 * @property CarbonImmutable $armed_at
 * @property \Illuminate\Database\Eloquent\Collection<int, Place> $places
 */
final class Rule extends Model
{
    protected $table = 'alertx_rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['options' => 'array', 'again' => 'boolean', 'urgent' => 'boolean', 'on' => 'boolean', 'armed_at' => 'immutable_datetime'];
    }

    /** @return BelongsToMany<Place, $this> */
    public function places(): BelongsToMany
    {
        return $this->belongsToMany(Place::class, 'alertx_rule_place', 'rule_id', 'place_id');
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'options' => (object) $this->options, 'again' => $this->again, 'urgent' => $this->urgent, 'on' => $this->on, 'by' => $this->user_name, 'places' => $this->places->modelKeys()];
    }
}
