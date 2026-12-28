<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\User;

/** The page of the owner of the panel. */
final class AdminController
{
    public function show(): JsonResponse
    {
        $people = User::query()->whereIn('uuid', (array) Rules::get('people'))->get(['uuid', 'username'])->all();

        return new JsonResponse([
            'settings' => array_map(Rules::get(...), array_combine($all = array_keys(Rules::DEFAULTS), $all)), 'between' => Rules::BETWEEN, 'people' => $people,
            'levels' => Level::said('panel'), 'address' => Address::mcp(), 'usable' => Address::usable(), 'root' => Address::root(),
            'connections' => Connection::query()->where('state', 'open')->where(Connection::running(...))->with('user')->latest('used_at')->limit(200)->get()->map(fn (Connection $one): array => $one->shown() + ['person' => $one->user?->username])->all(),
            'count' => Connection::query()->where('state', 'open')->where(Connection::running(...))->count(),
            'waiting' => AccountController::waiting(Step::query()->where('user_id', request()->user()->id)->where('level', 'panel')),
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $fields = ['on' => 'required|boolean', 'panel' => 'required|boolean', 'keys' => 'required|boolean', 'register' => 'required|boolean', 'level' => ['required', Rule::in(['look', 'work', 'everything'])], 'who' => ['required', Rule::in(['all', 'admins', 'list'])],
            'people' => 'present|array|max:500', 'people.*' => 'uuid', 'patterns' => 'present|array|max:100', 'patterns.*' => ['string', 'max:200', 'regex:~^[^\p{C}\\\\]+$~u', 'not_regex:~\.\.~']];
        foreach (Rules::BETWEEN as $field => [$min, $max]) {
            $fields[$field] = "required|integer|min:$min|max:$max";
        }
        $given = $request->validate($fields);
        if ($given['on'] && ! Address::usable()) {
            throw new Trouble('address_open');
        }
        $given['patterns'] = array_values(array_unique(array_map(fn (string $one): string => Path::clean(trim($one)), $given['patterns'])));
        $given['people'] = User::query()->whereIn('uuid', $given['people'])->pluck('uuid')->all();
        Extensions::settings('aiaccess')->setMany($given);
        Activity::event('user:aiaccess.settings')->actor($request->user())->subject($request->user())->property(['on' => $given['on'] ? 'on' : 'off', 'level' => $given['panel'] ? 'panel' : $given['level']])->log();
        // Off means off: nothing waits any longer, and what runs hears it before its next move.
        $given['on'] || Step::query()->where('state', 'waiting')->update(['state' => 'stopped', 'asked' => null, 'ended_at' => now()]);

        return $this->show();
    }

    public function steps(Request $request): JsonResponse
    {
        $asked = $request->validate(['before' => 'nullable|uuid', 'person' => 'nullable|string|max:191']);
        $all = Step::query()->with('link', 'server')->when($asked['person'] ?? null, fn ($query, string $name) => $query->whereIn('user_id', User::query()->where('username', $name)->select('id')));
        $page = AccountController::page($all, $asked['before'] ?? null);
        $people = Step::query()->whereIn('aiax_steps.uuid', array_column($page['steps'], 'id'))->join('users', 'users.id', '=', 'aiax_steps.user_id')->pluck('users.username', 'aiax_steps.uuid');

        return new JsonResponse(['steps' => array_map(fn (array $one): array => ['person' => $people[$one['id']] ?? '', 'back' => false] + $one, $page['steps'])] + $page);
    }

    /** One press ends every connection of everybody. */
    public function endAll(Request $request): JsonResponse
    {
        $count = DB::transaction(function (): int {
            $count = Connection::query()->where('state', '!=', 'ended')->update(['state' => 'ended', 'why' => 'owner', 'updated_at' => now()]);
            Token::query()->delete();
            Step::query()->where('state', 'waiting')->update(['state' => 'stopped', 'asked' => null, 'ended_at' => now()]);

            return $count;
        });
        Activity::event('user:aiaccess.all_ended')->actor($request->user())->subject($request->user())->property(['count' => (string) $count])->log();

        return $this->show();
    }

    public function end(string $connection): JsonResponse
    {
        Connection::query()->where('uuid', $connection)->firstOrFail()->end('owner');

        return $this->show();
    }
}
