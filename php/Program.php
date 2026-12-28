<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * An AI program as it introduced itself: with an address where its description lies, or by registering here. Its name is its own claim.
 *
 * @property int $id
 * @property string $hash
 * @property string $client
 * @property string $kind document or registered
 * @property string $name
 * @property list<string> $redirects
 */
final class Program extends Model
{
    protected $table = 'aiax_programs';

    protected $guarded = [];

    protected $casts = ['redirects' => 'array', 'read_at' => 'datetime'];

    /** A description is small. The specification speaks of about five kilobytes. */
    private const int DOCUMENT = 20_000;

    private const int REDIRECTS = 10;

    /** So many registered programs that nobody signed in with are kept. */
    private const int UNUSED = 2000;

    /** Finds a program by its id. One with an address is read there; for that somebody must be signed in. */
    public static function find(string $client, int $user): self
    {
        $known = self::query()->where('hash', hash('sha256', $client))->first();
        if (! str_contains($client, '://')) {
            return $known !== null && $known->client === $client ? $known : throw new Trouble('program_unknown');
        }
        if ($known !== null && $known->read_at !== null && $known->read_at->isAfter(now()->subHour())) {
            return $known;
        }
        // Whoever is signed in could use this to knock on other people's doors.
        if (! RateLimiter::attempt("aiax:document:$user", 10, fn (): bool => true, 600)) {
            throw new Trouble('program_often', status: 429);
        }

        return self::document($client);
    }

    private static function document(string $client): self
    {
        $parts = parse_url($client);
        $path = is_array($parts) ? ($parts['path'] ?? '') : '';
        if (! is_array($parts) || $path === '' || $path === '/' || isset($parts['query']) || preg_match('~/\.{1,2}(?:/|$)|%2e~i', $path) === 1) {
            throw new Trouble('program_address');
        }
        try {
            $answer = Outside::to($client, 6)->get($client);
        } catch (Trouble $trouble) {
            throw $trouble;
        } catch (Throwable) {
            throw new Trouble('program_silent', ['host' => (string) ($parts['host'] ?? '')]);
        }
        $body = $answer->body();
        $said = $answer->status() === 200 && strlen($body) <= self::DOCUMENT ? json_decode($body, true, 12) : null;
        if (! is_array($said) || ($said['client_id'] ?? null) !== $client || isset($said['client_secret'])) {
            throw new Trouble('program_document', ['host' => (string) ($parts['host'] ?? '')]);
        }
        if (! in_array($said['token_endpoint_auth_method'] ?? 'none', ['none'], true)) {
            throw new Trouble('program_document', ['host' => (string) ($parts['host'] ?? '')]);
        }

        return self::keep($client, 'document', $said);
    }

    /** @param array<string, mixed> $said */
    public static function register(array $said): self
    {
        $program = self::keep((string) Str::uuid(), 'registered', $said);
        // Everybody may register, so there is an end to it: the oldest that nobody signed in with go. Nobody can keep others out by filling this up.
        $unused = self::query()->where('kind', 'registered')->whereNotExists(fn ($query) => $query->from('aiax_connections')->whereColumn('aiax_connections.program_id', 'aiax_programs.id'));
        $last = (clone $unused)->latest('id')->offset(self::UNUSED)->value('id');
        $last === null || $unused->where('id', '<=', $last)->delete();

        return $program;
    }

    /** @param array<string, mixed> $said */
    private static function keep(string $client, string $kind, array $said): self
    {
        $redirects = $said['redirect_uris'] ?? null;
        if (! is_array($redirects) || $redirects === [] || count($redirects) > self::REDIRECTS || ! array_all($redirects, fn (mixed $one): bool => is_string($one) && self::isRedirect($one))) {
            throw new Trouble('program_redirect');
        }
        $name = Say::name(is_string($said['client_name'] ?? null) ? $said['client_name'] : '');
        if ($name === '') {
            throw new Trouble('program_name');
        }

        return self::query()->updateOrCreate(['hash' => hash('sha256', $client)], ['client' => $client, 'kind' => $kind, 'name' => $name, 'redirects' => array_values($redirects), 'read_at' => now()]);
    }

    /** Only https, or a program on the person's own computer. Nothing else ever gets a code. */
    public static function isRedirect(string $address): bool
    {
        $parts = parse_url($address);
        if (! is_array($parts) || strlen($address) > 500 || preg_match('~[^\x21-\x7e]|[\\\\<>"\'`{}|^]~', $address) === 1 || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || ($parts['host'] ?? '') === '') {
            return false;
        }

        return match ($parts['scheme'] ?? '') {
            'https' => true,
            'http' => Address::isHere($parts['host']),
            default => false,
        };
    }

    /** Letter for letter. On this computer the port may be another one, because the program takes the one that is free. */
    public function allows(string $address): bool
    {
        if (! self::isRedirect($address)) {
            return false;
        }

        return array_any($this->redirects, fn (string $one): bool => $one === $address || (self::here($one) !== null && self::here($one) === self::here($address)));
    }

    private static function here(string $address): ?string
    {
        $parts = parse_url($address);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'http' && Address::isHere($parts['host'] ?? '')
            ? $parts['host'].($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '') : null;
    }

    /** Where it says it comes from. Empty when there is nothing to hold it to. */
    public function host(): string
    {
        return $this->kind === 'document' ? (string) parse_url($this->client, PHP_URL_HOST) : '';
    }
}
