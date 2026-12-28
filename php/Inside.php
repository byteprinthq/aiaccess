<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Contracts\HasAbilities;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/**
 * Asks the panel the way its own page does: the same address, the same checks of rights, limits and states, as this person and in this
 * moment. Nothing here works around the panel, so a right that was taken away is gone here as well.
 */
final class Inside
{
    /** The program whose name stands beside every line the panel writes meanwhile. */
    private static ?string $program = null;

    /** Whether the person pressed for this very step. */
    public bool $pressed = false;

    /** Whether everything that changes something waits, also what would be harmless on its own: for taking back. */
    public bool $always = false;

    /** Whether something went out already. Then a step cannot wait any more, it can only fail. */
    private bool $sent = false;

    public function __construct(private readonly Stands $gate) {}

    public function user(): User
    {
        return $this->gate->user();
    }

    /**
     * Asks the door about something that comes later in the same step, before the first request goes out.
     *
     * @param  array<string, mixed>|string|null  $body
     */
    public function ahead(Server $server, string $method, string $path, array|string|null $body = null): void
    {
        $this->door($method, "/api/client/servers/$server->uuid$path", $body, []);
    }

    /**
     * @param  array<string, mixed>|string|null  $body
     * @param  array<string, mixed>  $query
     */
    private function door(string $method, string $path, array|string|null $body, array $query): void
    {
        // A person who takes a step back at the panel does it themselves. Everything else comes from a program.
        if ($method === 'GET' || ! $this->gate instanceof Gate) {
            return;
        }
        $said = Door::decide($this, $method, $path, $body, $query);
        if ($said->never() !== null) {
            throw new No($said->never());
        }
        if (($said === Verdict::Go && ! $this->always) || $this->pressed) {
            return;
        }
        // The person may lift the press for one connection, but not for deleting something of the whole panel.
        // What could open a shell needs the second tick as well.
        if ($this->gate->connection->lifted && ($said !== Verdict::Shell || $this->gate->connection->shell) && ! ($method === 'DELETE' && str_starts_with($path, '/api/admin/'))) {
            return;
        }
        throw $this->sent ? new No('A part of this was done. The rest would have to wait for the person, so it was not done. Look at how it is now.', 'failed') : new Waits;
    }

    /** Lines the panel itself writes into its log carry the name of the program. */
    public static function mark(ActivityLog $line): void
    {
        if (self::$program !== null) {
            $line->properties = collect($line->properties ?? [])->put('ai_program', self::$program);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $does
     * @return T
     */
    public static function marked(string $program, callable $does): mixed
    {
        $before = self::$program;
        self::$program = $program;
        try {
            return $does();
        } finally {
            self::$program = $before;
        }
    }

    /**
     * @param  array<string, mixed>|string|null  $body  a text is sent as it is
     * @return array<string, mixed>
     */
    public function client(Server $server, string $method, string $path, array|string|null $body = null, array $query = []): array
    {
        return $this->read($this->ask($method, "/api/client/servers/$server->uuid$path", $body, $query));
    }

    public function text(Server $server, string $path, array $query = []): string
    {
        return $this->ask('GET', "/api/client/servers/$server->uuid$path", null, $query);
    }

    /** @return array<string, mixed> */
    public function admin(string $method, string $path, ?array $body = null, array $query = []): array
    {
        if (! $this->gate->mayPanel()) {
            throw new No('This connection may not work on the panel itself.');
        }

        return $this->read($this->ask($method, "/api/admin$path", $body, $query));
    }

    /**
     * An address of another extension. Its routes are only there when the panel was opened for them, so they are added by that extension itself.
     *
     * @return array<string, mixed>
     */
    public function extension(string $id, Server $server, string $method, string $path, ?array $body = null, array $query = []): array
    {
        self::open($id);

        return $this->client($server, $method, "/extensions/$id".($path === '/' ? '' : $path), $body, $query);
    }

    public static function there(string $id): bool
    {
        try {
            return app(ExtensionRepository::class)->enabled()->has($id);
        } catch (Throwable) {
            return false;
        }
    }

    private static function open(string $id): void
    {
        $extension = app(ExtensionRepository::class)->enabled()->get($id) ?? throw new No("The extension $id is not there any more.");
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), "extensions.$id.")) {
                return;
            }
        }
        $provider = app()->getProvider($extension->provider);
        if (! $provider instanceof ExtensionProvider) {
            throw new No("The extension $id did not start.", 'failed');
        }
        (fn () => $this->registerApiRoutes())->call($provider);
    }

    /** @param array<string, mixed>|string|null $body */
    private function ask(string $method, string $path, array|string|null $body, array $query): string
    {
        $this->gate->still();
        $this->gate instanceof Gate && self::leaves($this->gate, str_starts_with($path, '/api/admin') ? 'admin' : 'client');
        $this->door($method, $path, $body, $query);
        $this->sent = $this->sent || $method !== 'GET';
        $address = Address::root().$path.($query === [] ? '' : '?'.http_build_query($query));
        $content = is_string($body) ? $body : ($body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        $inner = Request::create($address, $method, server: [
            'REMOTE_ADDR' => (string) request()->ip(), 'HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'AI access',
            'CONTENT_TYPE' => is_string($body) ? 'text/plain' : 'application/json',
        ], content: $content);

        $outer = app('request');
        $locale = app()->getLocale();
        $guard = Auth::guard('sanctum');
        $before = Auth::getDefaultDriver();
        $user = $this->gate->user()->withAccessToken($this->pass());
        // The panel's pages for people teach the router what "user" means on a server. For its administration it means something else.
        $router = app('router');
        $means = (fn (): array => $this->binders)->call($router);
        (fn () => $this->binders = array_diff_key($means, ['user' => 1]))->call($router);
        try {
            $guard->setUser($user);
            // Kept in memory only: it says "this person, by a program", and has none of the powers of a signed-in browser.
            $answer = app(Kernel::class)->handle($inner);
        } finally {
            (fn () => $this->binders = $means)->call($router);
            app()->instance('request', $outer);
            Facade::clearResolvedInstance('request');
            app()->setLocale($locale);
            Auth::shouldUse($before);
            if ($guard instanceof \Illuminate\Auth\RequestGuard) {
                $guard->forgetUser();
            }
            app()->forgetScopedInstances();
        }
        $said = (string) $answer->getContent();
        if ($answer->isSuccessful()) {
            return $said;
        }
        throw self::refused($answer->getStatusCode(), $said);
    }

    /**
     * The panel counts requests of a person, and those of a program are among them. A part always stays for the person: otherwise a busy
     * program could use them all up, and nobody could press "Stop now".
     */
    private static function leaves(Gate $gate, string $kind): void
    {
        $most = max(10, intdiv((int) config("http.rate_limit.$kind", 256) * 3, 5));
        if (! RateLimiter::attempt("aiax:asks:$kind:".$gate->user->id, $most, fn (): bool => true, 60 * max(1, (int) config("http.rate_limit.{$kind}_period", 1)))) {
            throw new No('Too many steps in one minute. Wait a minute before you go on.');
        }
    }

    private function pass(): HasAbilities
    {
        $key = new ApiKey;
        $key->forceFill(['user_id' => $this->gate->user()->id, 'key_type' => ApiKey::TYPE_ACCOUNT, 'identifier' => 'ai-access', 'allowed_ips' => [], 'memo' => 'AI access']);

        return $key;
    }

    /** The panel's own words, without anything of its inside. */
    private static function refused(int $status, string $said): No
    {
        $data = json_decode($said, true);
        $words = is_array($data) ? (isset($data['errors']) && is_array($data['errors']) ? implode(' ', array_filter(array_map(fn (mixed $one): string => is_array($one) ? (string) ($one['detail'] ?? '') : '', $data['errors']))) : (string) ($data['message'] ?? '')) : '';
        $extra = is_array($data) ? array_filter(array_intersect_key($data, ['stop' => 1, 'about' => 1, 'code' => 1, 'reason' => 1]), is_scalar(...)) : [];
        $words = Say::name($words, 600).($extra === [] ? '' : ' ('.Say::name(implode(', ', array_map(strval(...), $extra)), 200).')');

        return match (true) {
            $status === 403 => new No('The panel says no: the person this connection belongs to does not have the right for this here.'.($words === '' ? '' : " It said: $words")),
            $status === 404 => new No('This is not there.', gone: true),
            $status === 429 => new No('The panel says: too many requests. Wait a minute before the next one.'),
            $status >= 500 => new No('The panel or the node did not manage it'.($words === '' ? '.' : ": $words"), 'failed'),
            default => new No('The panel did not take it: '.($words === '' ? "answer $status" : $words), 'failed'),
        };
    }

    /** @return array<string, mixed> */
    private function read(string $said): array
    {
        $data = $said === '' ? [] : json_decode($said, true);

        return is_array($data) ? $data : [];
    }
}
