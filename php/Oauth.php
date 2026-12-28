<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/** The sign-in for programs: OAuth 2.1 for programs without a secret of their own, always with PKCE. The page for the person is in Consent. */
final class Oauth
{
    /** @return list<string> */
    public static function scopes(): array
    {
        return Rules::get('panel') ? Level::ALL : array_slice(Level::ALL, 0, 3);
    }

    /** What this address protects and who signs people in for it (RFC 9728). */
    public function resource(): JsonResponse
    {
        return $this->said(['resource' => Address::mcp(), 'authorization_servers' => [Address::root()], 'scopes_supported' => self::scopes(), 'bearer_methods_supported' => ['header'], 'resource_name' => Say::name((string) config('app.name'), 60).' (AI access)']);
    }

    /** Where the parts of the sign-in are (RFC 8414). */
    public function server(): JsonResponse
    {
        return $this->said([
            'issuer' => Address::root(), 'authorization_endpoint' => Address::mcp().'/authorize', 'token_endpoint' => Address::mcp().'/token', 'revocation_endpoint' => Address::mcp().'/revoke',
            'scopes_supported' => self::scopes(), 'response_types_supported' => ['code'], 'response_modes_supported' => ['query'], 'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'], 'revocation_endpoint_auth_methods_supported' => ['none'], 'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => true, 'authorization_response_iss_parameter_supported' => true,
        ] + (Rules::get('register') ? ['registration_endpoint' => Address::mcp().'/register'] : []));
    }

    /** Programs without an address of their own introduce themselves here (RFC 7591). Everybody can do that, so a name from here proves nothing. */
    public function register(Request $request): JsonResponse
    {
        if (! Rules::on() || ! Rules::get('register')) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }
        if (($no = Mcp::foreign($request)) !== null) {
            return $no;
        }
        if (! RateLimiter::attempt('aiax:register:'.$request->ip(), 10, fn (): bool => true, 3600)) {
            return $this->no('temporarily_unavailable', 'Too many programs registered. Try it later.', 429);
        }
        $said = strlen((string) $request->getContent()) <= 20_000 ? json_decode((string) $request->getContent(), true, 8) : null;
        if (! is_array($said)) {
            return $this->no('invalid_client_metadata', 'This is not a description of a program.');
        }
        if (! in_array($said['token_endpoint_auth_method'] ?? 'none', ['none', 'client_secret_basic', 'client_secret_post'], true)) {
            return $this->no('invalid_client_metadata', 'Only programs without a secret are known here.');
        }
        try {
            $program = Program::register($said);
        } catch (Trouble $trouble) {
            return $this->no($trouble->reason === 'program_redirect' ? 'invalid_redirect_uri' : 'invalid_client_metadata', $trouble->getMessage());
        }

        return (new JsonResponse(['client_id' => $program->client, 'client_id_issued_at' => now()->getTimestamp(), 'client_name' => $program->name, 'redirect_uris' => $program->redirects, 'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none'], 201, options: JSON_UNESCAPED_SLASHES))->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** A code or a refresh token goes in, a short token and a new refresh token come out. */
    public function token(Request $request): JsonResponse
    {
        if (! Rules::on()) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }
        if (($no = Mcp::foreign($request)) !== null) {
            return $no;
        }
        if (! RateLimiter::attempt('aiax:token:'.$request->ip(), 60, fn (): bool => true)) {
            return $this->no('temporarily_unavailable', 'Too many requests.', 429);
        }
        // Only from the body: what stands in an address ends up in logs.
        $given = array_filter($request->request->all(), is_string(...));
        $resource = $given['resource'] ?? null;
        if ($resource !== null && ! self::isOurs($resource)) {
            return $this->no('invalid_target', 'Tokens are only given for this panel.');
        }

        return match ($given['grant_type'] ?? '') {
            'authorization_code' => $this->code($given, (string) $request->ip()),
            'refresh_token' => $this->refresh($given, (string) $request->ip()),
            default => $this->no('unsupported_grant_type', 'Only authorization_code and refresh_token are known here.'),
        };
    }

    /** @param array<string, string> $given */
    private function code(array $given, string $ip): JsonResponse
    {
        $no = fn (): JsonResponse => $this->no('invalid_grant', 'This code does not hold.');
        $code = Token::look($given['code'] ?? '', 'code');
        if ($code === null) {
            return $no();
        }
        if (! $code->spend()) {
            // Somebody has it who should not: what came of the first time ends as well.
            $code->link->end('twice');

            return $no();
        }
        $bound = (array) $code->bound;
        $verifier = $given['code_verifier'] ?? '';
        $fits = $code->lives() && $code->link->state === 'asked'
            && hash_equals($bound['client'] ?? '', $given['client_id'] ?? '')
            && hash_equals($bound['redirect'] ?? '', $given['redirect_uri'] ?? '')
            && preg_match('~^[A-Za-z0-9._\~-]{43,128}$~D', $verifier) === 1
            && hash_equals($bound['challenge'] ?? '', self::challenge($verifier));
        if (! $fits) {
            $code->link->end('refused');

            return $no();
        }
        Connection::query()->whereKey($code->connection_id)->where('state', 'asked')->update(['state' => 'open', 'used_at' => now(), 'used_ip' => $ip]);

        return $this->pair($code->link->refresh(), $ip);
    }

    /** @param array<string, string> $given */
    private function refresh(array $given, string $ip): JsonResponse
    {
        $no = fn (): JsonResponse => $this->no('invalid_grant', 'This connection has ended. Sign in again.');
        $token = Token::look($given['refresh_token'] ?? '', 'refresh');
        if ($token === null) {
            return $no();
        }
        if ($token->used_at !== null || ! $token->spend()) {
            // Used a second time after a while: one of the two is a thief, and nobody can tell which.
            $token->refresh()->justUsed() || $token->link->end('twice');

            return $no();
        }
        $bound = (string) ($token->link->program_id === null ? '' : Program::query()->whereKey($token->link->program_id)->value('client'));
        if (! $token->lives() || ! hash_equals($bound, $given['client_id'] ?? $bound)) {
            return $no();
        }

        return $this->pair($token->link, $ip);
    }

    private function pair(Connection $connection, string $ip): JsonResponse
    {
        if (Gate::of($connection, $ip) === null) {
            return $this->no('invalid_grant', 'This connection has ended. Sign in again.');
        }

        return (new JsonResponse(Token::pair($connection)))->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /** A program signs out. Whatever comes, the answer is the same (RFC 7009). */
    public function revoke(Request $request): Response
    {
        if (Rules::on() && Mcp::foreign($request) === null && RateLimiter::attempt('aiax:token:'.$request->ip(), 60, fn (): bool => true)) {
            $token = Token::look((string) $request->request->get('token'), 'access', 'refresh');
            $token?->link->end('program');
        }

        return new Response('', 200, ['Cache-Control' => 'no-store']);
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** The one thing tokens are given for. A slash at the end means the same. */
    public static function isOurs(string $resource): bool
    {
        return rtrim($resource, "/") === Address::mcp();
    }

    /** @param array<string, mixed> $data */
    private function said(array $data): JsonResponse
    {
        if (! Rules::on()) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        // Public, the same for everybody and without cookies, so a program in a browser may read it as well.
        return (new JsonResponse($data, options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->withHeaders(['Cache-Control' => 'public, max-age=300', 'Access-Control-Allow-Origin' => '*']);
    }

    private function no(string $error, string $words, int $status = 400): JsonResponse
    {
        return (new JsonResponse(['error' => $error, 'error_description' => $words], $status))->withHeaders(['Cache-Control' => 'no-store']);
    }
}
