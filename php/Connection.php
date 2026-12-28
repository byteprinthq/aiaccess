<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One AI program that works for one person.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int|null $program_id
 * @property string $kind sign or key
 * @property string $name
 * @property string $host
 * @property string $level
 * @property list<string>|null $servers the chosen ones, or null for all of this person
 * @property list<string> $off groups of steps that are switched off
 * @property bool $lifted whether steps that cannot be undone run without a press
 * @property bool $shell whether that is also so for what could open a shell; never without the first
 * @property list<string> $ips
 * @property string $state asked, open or ended
 * @property string|null $why
 * @property \Carbon\CarbonImmutable|null $ends_at
 * @property \Carbon\CarbonImmutable|null $used_at
 * @property User|null $user
 */
final class Connection extends Model
{
    protected $table = 'aiax_connections';

    protected $guarded = [];

    protected $casts = ['servers' => 'array', 'off' => 'array', 'lifted' => 'boolean', 'shell' => 'boolean', 'ips' => 'array', 'ends_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param array<string, mixed> $chosen level, servers, off, lifted, shell, ips, days */
    public static function begin(User $user, string $kind, string $name, string $host, ?int $program, array $chosen): self
    {
        $open = self::query()->where('user_id', $user->id)->where('state', 'open')->where(self::running(...))->count();
        if ($open >= Rules::number('connections')) {
            throw new Trouble('connections_full', ['count' => Rules::number('connections')], 409);
        }

        return self::query()->create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'program_id' => $program, 'kind' => $kind, 'name' => $name, 'host' => $host, 'state' => $kind === 'key' ? 'open' : 'asked',
            'ends_at' => now()->addDays(min((int) $chosen['days'], Rules::number('days'))),
        ] + self::fitting($user, $chosen));
    }

    /**
     * What a person chose, held against what this person may give away.
     *
     * @param  array<string, mixed>  $chosen
     * @return array<string, mixed>
     */
    public static function fitting(User $user, array $chosen): array
    {
        $level = (string) $chosen['level'];
        if (Level::number($level) < 0 || ! Level::has(Level::highest($user), $level)) {
            throw new Trouble('level_high', status: 403);
        }
        $servers = $chosen['servers'] ?? null;
        if ($servers !== null) {
            $servers = array_values(array_unique(array_map(strval(...), (array) $servers)));
            // An administrator may choose any server by name; everybody else only their own.
            $there = ($user->root_admin ? Server::query() : $user->accessibleServers())->whereIn('servers.uuid', $servers)->pluck('servers.uuid')->all();
            if ($servers === [] || count($there) !== count($servers)) {
                throw new Trouble('servers_unknown');
            }
        }

        return [
            'level' => $level, 'servers' => $servers, 'off' => array_values(array_intersect(array_keys(Level::GROUPS), (array) ($chosen['off'] ?? []))),
            'lifted' => (bool) ($chosen['lifted'] ?? false), 'shell' => ($chosen['lifted'] ?? false) && ($chosen['shell'] ?? false), 'ips' => array_values((array) ($chosen['ips'] ?? [])),
        ];
    }

    /** @param Builder<self> $query */
    public static function running(Builder $query): void
    {
        $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
    }

    public function lives(): bool
    {
        return $this->state === 'open' && ($this->ends_at === null || $this->ends_at->isFuture());
    }

    /** The level that holds now: what was given, what the owner allows by now, and what this person is by now. */
    public function height(User $user): string
    {
        return Level::lower($this->level, Level::highest($user));
    }

    /** Ends it for good: its tokens go, and what waits for a press waits no longer. */
    public function end(string $why): void
    {
        DB::transaction(function () use ($why): void {
            self::query()->whereKey($this->id)->where('state', '!=', 'ended')->update(['state' => 'ended', 'why' => $why, 'updated_at' => now()]);
            Token::query()->where('connection_id', $this->id)->delete();
            Step::query()->where('connection_id', $this->id)->where('state', 'waiting')->update(['state' => 'stopped', 'asked' => null, 'ended_at' => now()]);
        });
        $this->refresh();
    }

    /** @return array<string, mixed> */
    public function shown(): array
    {
        $names = $this->servers === null ? null : Server::query()->whereIn('uuid', $this->servers)->get(['uuid', 'name'])->map(fn (Server $one): array => ['uuid' => $one->uuid, 'name' => $one->name])->all();

        return [
            'id' => $this->uuid, 'kind' => $this->kind, 'name' => $this->name, 'host' => $this->host, 'level' => $this->level, 'servers' => $names, 'off' => $this->off, 'lifted' => $this->lifted, 'shell' => $this->shell, 'ips' => $this->ips,
            'state' => $this->state === 'open' && ! $this->lives() ? 'ended' : $this->state, 'why' => $this->why ?? ($this->lives() || $this->state !== 'open' ? null : 'time'),
            'ends_at' => $this->ends_at?->toIso8601String(), 'used_at' => $this->used_at?->toIso8601String(), 'used_ip' => $this->used_ip, 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
