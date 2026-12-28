<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\Server;

/**
 * One thing an AI program did or wants to do.
 *
 * @property int $id
 * @property string $uuid
 * @property int $connection_id
 * @property int $user_id
 * @property int|null $server_id
 * @property string $tool
 * @property string $group
 * @property string $level
 * @property string $about
 * @property string $state waiting, running, done, failed, refused, expired, stopped, undone
 * @property array<string, mixed>|null $asked
 * @property string|null $asked_hash
 * @property string|null $answer
 * @property array<string, mixed>|null $back
 * @property \Carbon\CarbonImmutable|null $waits_until
 * @property \Carbon\CarbonImmutable|null $ended_at
 * @property \Carbon\CarbonImmutable|null $created_at
 * @property Connection $link
 * @property Server|null $server
 */
final class Step extends Model
{
    /** How long a step waits for a press. */
    public const int WAITS = 600;

    /** So long after its last sign a running step was cut off. */
    public const int LOST = 180;

    protected $table = 'aiax_steps';

    protected $guarded = [];

    protected $casts = ['asked' => 'encrypted:array', 'answer' => 'encrypted', 'back' => 'encrypted:array', 'waits_until' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];

    /** @return BelongsTo<Connection, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(Connection::class, 'connection_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** Goes from one state into another. Of two that come at once only one gets a yes. */
    public function turn(string $from, string $to): bool
    {
        $done = self::query()->whereKey($this->id)->where('state', $from)->update(['state' => $to, 'updated_at' => now()]) === 1;
        $done && $this->refresh();

        return $done;
    }

    public function finish(string $state, string $answer, ?array $back = null): void
    {
        $this->forceFill(['state' => $state, 'answer' => mb_strcut($answer, 0, 400_000), 'back' => $back, 'asked' => null, 'ended_at' => now()])->save();
    }

    /** The state as it is, also when nobody tidied up yet. */
    public function now(): string
    {
        return match (true) {
            $this->state === 'waiting' && ($this->waits_until === null || $this->waits_until->isPast()) => 'expired',
            $this->state === 'running' && $this->updated_at !== null && $this->updated_at->isBefore(now()->subSeconds(self::LOST)) => 'failed',
            default => $this->state,
        };
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        $tool = Tools::known($this->tool);

        return [
            'id' => $this->uuid, 'tool' => $this->tool, 'title' => $tool === null ? $this->tool : $tool->titled(), 'group' => $this->group, 'level' => $this->level, 'about' => $this->about, 'state' => $this->now(),
            'program' => $this->link->name, 'connection' => $this->link->uuid,
            'server' => $this->server === null ? null : ['id' => $this->server->uuidShort, 'name' => $this->server->name],
            'back' => $this->state === 'done' && $this->back !== null, 'panel' => $this->level === 'panel',
            'waits_until' => $this->now() === 'waiting' ? $this->waits_until?->toIso8601String() : null,
            'at' => $this->created_at?->toIso8601String(), 'ended_at' => $this->ended_at?->toIso8601String(),
        ];
    }
}
