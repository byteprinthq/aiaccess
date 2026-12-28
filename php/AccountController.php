<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** The page AI access of a person's account. Only a signed-in browser gets here: keys of the panel, and so programs, do not. */
final class AccountController
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $on = Rules::on();
        $lets = $on && Rules::lets($user);
        $highest = Level::highest($user);

        return new JsonResponse([
            'on' => $on, 'lets' => $lets, 'why' => $lets ? null : ($on ? (Rules::lacksFactor($user) ? 'factor' : 'not_you') : 'off'),
            'address' => Address::mcp(), 'metadata' => Address::mcp().'/server', 'name' => self::short(), 'highest' => $highest, 'keys' => (bool) Rules::get('keys'),
            'levels' => Level::said($highest), 'groups' => Level::groups(),
            'days' => Rules::number('days'), 'most' => Rules::number('connections'),
            'servers' => $user->accessibleServers()->orderBy('servers.name')->limit(500)->get()->map(fn (Server $one): array => ['uuid' => $one->uuid, 'name' => $one->name])->all(),
            'connections' => Connection::query()->where('user_id', $user->id)->where('state', '!=', 'asked')->orderByRaw("state = 'open' desc")->latest('id')->limit(60)->get()->map(fn (Connection $one): array => $one->shown())->all(),
            'waiting' => self::waiting(Step::query()->where('user_id', $user->id)),
        ]);
    }

    /** Asked once by the menu of the servers. */
    public function here(): JsonResponse
    {
        return new JsonResponse(['on' => Rules::on()]);
    }

    /** The name the server gets in a program: letters and numbers only, so it fits into one line everywhere. */
    private static function short(): string
    {
        $name = trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower((string) config('app.name'))), '-');

        return $name === '' ? 'panel' : substr($name, 0, 30);
    }

    /** @param \Illuminate\Database\Eloquent\Builder<Step> $all @return list<array<string, mixed>> */
    public static function waiting(\Illuminate\Database\Eloquent\Builder $all): array
    {
        return $all->with('link', 'server')->where('state', 'waiting')->where('waits_until', '>', now())->oldest('id')->limit(20)->get()->map(fn (Step $one): array => $one->shown() + ['asked' => self::readable($one)])->all();
    }

    /**
     * What exactly would happen, for the eyes of the person who presses.
     *
     * @return list<array{name: string, value: string}>
     */
    public static function readable(Step $step): array
    {
        $asked = array_diff_key((array) $step->asked, ['server' => 1]);
        $facts = Facts::of($step->tool, $asked, $step->server, $step->connection_id);

        return array_map(fn (string|int $name, mixed $value): array => ['name' => (string) $name, 'value' => Facts::visible(match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            self::isPlain($value) => implode("\n", $value),
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        }.(isset($facts[$name]) ? "\n".$facts[$name] : ''))], array_keys($asked), array_values($asked));
    }

    /** A list of words that can stand one below the other without anything hiding in it, such as a line break or a sign that turns the text around. */
    private static function isPlain(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value) && array_all($value, fn (mixed $one): bool => is_string($one) && $one !== '' && $one === trim($one) && preg_match('~^\P{C}+$~Du', $one) === 1);
    }

    public function steps(Request $request): JsonResponse
    {
        $asked = $request->validate(['connection' => 'nullable|uuid', 'before' => 'nullable|uuid']);
        $all = Step::query()->with('link', 'server')->where('user_id', $request->user()->id)->when($asked['connection'] ?? null, fn ($query, string $uuid) => $query->whereRelation('link', 'uuid', $uuid));

        return new JsonResponse(self::page($all, $asked['before'] ?? null));
    }

    /** @param \Illuminate\Database\Eloquent\Builder<Step> $all @return array<string, mixed> */
    public static function page(\Illuminate\Database\Eloquent\Builder $all, ?string $before): array
    {
        $from = $before === null ? null : Step::query()->where('uuid', $before)->value('id');
        $found = $all->when($from, fn ($query, int $id) => $query->where('id', '<', $id))->latest('id')->limit(51)->get(['id', 'uuid', 'connection_id', 'user_id', 'server_id', 'tool', 'group', 'level', 'about', 'state', 'back', 'waits_until', 'ended_at', 'created_at', 'updated_at']);

        return ['steps' => $found->take(50)->map(fn (Step $one): array => $one->shown())->values()->all(), 'more' => $found->count() > 50];
    }

    public function step(Request $request, string $step): JsonResponse
    {
        $step = self::mine($request, $step);

        return new JsonResponse($step->shown() + ['asked' => self::readable($step), 'answer' => $step->answer]);
    }

    public function press(Request $request, string $step): JsonResponse
    {
        return new JsonResponse(Runner::press(self::mine($request, $step), (string) $request->ip())->shown());
    }

    public function refuse(Request $request, string $step): JsonResponse
    {
        $step = self::mine($request, $step);
        if (! $step->turn('waiting', 'refused')) {
            throw new Trouble('step_gone', status: 409);
        }
        $step->forceFill(['asked' => null, 'ended_at' => now()])->save();

        return new JsonResponse($step->shown());
    }

    public function back(Request $request, string $step): JsonResponse
    {
        $step = self::mine($request, $step);
        try {
            Runner::takeBack($step, new Person($request->user()));
        } catch (No $no) {
            throw new Trouble('not_back', ['why' => $no->getMessage()], 409);
        }

        return new JsonResponse($step->refresh()->shown());
    }

    private static function mine(Request $request, string $uuid): Step
    {
        return Step::query()->with('link', 'server')->where('user_id', $request->user()->id)->where('uuid', $uuid)->firstOrFail();
    }

    /** Makes a key. It stands in this one answer and nowhere else. */
    public function key(Request $request): JsonResponse
    {
        $user = $request->user();
        self::open($user);
        if (! Rules::get('keys')) {
            throw new Trouble('keys_off', status: 403);
        }
        $given = $request->validate(['name' => 'required|string|max:60'] + $this->fields() + ['days' => 'required|integer|min:1|max:'.Rules::number('days'), 'ips' => 'present|array|max:20', 'ips.*' => ['string', 'max:49', self::address(...)]]);
        $name = Say::name($given['name']);
        if ($name === '') {
            throw new Trouble('program_name');
        }
        $connection = Connection::begin($user, 'key', $name, '', null, $given);
        $key = Token::make($connection, 'key', null);
        Note::write($user, 'key', ['program' => $name, 'level' => $connection->level]);

        return (new JsonResponse(['key' => $key, 'connection' => $connection->refresh()->shown()], 201))->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function change(Request $request, string $connection): JsonResponse
    {
        $user = $request->user();
        self::open($user);
        $connection = $this->own($request, $connection);
        if (! $connection->lives()) {
            throw new Trouble('connection_over', status: 409);
        }
        $given = $request->validate($this->fields() + ['ips' => 'present|array|max:20', 'ips.*' => ['string', 'max:49', self::address(...)]]);
        $connection->update(Connection::fitting($user, $given));
        Note::write($user, 'changed', ['program' => $connection->name, 'level' => $connection->level]);

        return new JsonResponse($connection->refresh()->shown());
    }

    public function end(Request $request, string $connection): JsonResponse
    {
        $connection = $this->own($request, $connection);
        $connection->end('person');
        Note::write($request->user(), 'ended', ['program' => $connection->name]);

        return new JsonResponse($connection->shown());
    }

    private function own(Request $request, string $uuid): Connection
    {
        return Connection::query()->where('user_id', $request->user()->id)->where('uuid', $uuid)->firstOrFail();
    }

    private static function open(User $user): void
    {
        if (! Rules::on() || ! Rules::lets($user)) {
            throw new Trouble('page_no_not_you', status: 403);
        }
    }

    /** @return array<string, mixed> */
    private function fields(): array
    {
        return ['level' => ['required', Rule::in(Level::ALL)], 'servers' => 'present|nullable|array|max:500', 'servers.*' => 'uuid', 'off' => 'present|array', 'off.*' => [Rule::in(array_keys(Level::GROUPS))], 'lifted' => 'required|boolean', 'shell' => 'boolean'];
    }

    private static function address(string $field, mixed $value, Closure $fail): void
    {
        [$ip, $bits] = explode('/', (string) $value, 2) + [1 => null];
        $four = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($four ? 32 : 128) || (int) $bits < 1))) {
            $fail(Rules::say('ip', ['ip' => mb_substr((string) $value, 0, 60)]));
        }
    }
}
