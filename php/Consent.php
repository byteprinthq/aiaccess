<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Themes\ThemeResolver;
use Symfony\Component\HttpFoundation\Response as Answer;

/**
 * The page where a person says yes to a program. It is made here, without any script and without anything of other extensions on it, so
 * nothing can press the button for somebody. What was asked for lies in the session; the form carries its number only.
 */
final class Consent
{
    private const int MINUTES = 10;

    /** @param Closure(Request): Answer $next */
    public function handle(Request $request, Closure $next): Answer
    {
        // The words of this page are for the person who is signed in.
        app()->setLocale((string) ($request->user()->language ?? app()->getLocale()));

        return $next($request);
    }

    public function show(Request $request): Answer
    {
        if (! Rules::on()) {
            return $this->sorry('off', 404);
        }
        $user = $request->user();
        if (! Rules::lets($user)) {
            return $this->sorry(Rules::lacksFactor($user) ? 'factor' : 'not_you', 403);
        }
        if (! RateLimiter::attempt("aiax:ask:$user->id", 30, fn (): bool => true, 600)) {
            return $this->sorry('slower', 429);
        }
        $given = array_filter($request->query->all(), is_string(...));
        // Until the program and its address are known, nothing is sent anywhere: whoever made this up gets no answer.
        try {
            $program = Program::find($given['client_id'] ?? '', $user->id);
        } catch (Trouble $trouble) {
            return $this->page('<h1>'.e(Rules::say('page_no')).'</h1><p>'.e($trouble->getMessage()).'</p>', $trouble->status);
        }
        $redirect = $given['redirect_uri'] ?? '';
        if (! $program->allows($redirect)) {
            return $this->sorry('redirect', 400);
        }
        $state = $given['state'] ?? null;
        $no = fn (string $error, string $words): RedirectResponse => $this->away($redirect, ['error' => $error, 'error_description' => $words], $state);
        if (count($request->query->all()) !== count($given) || strlen((string) $state) > 2000) {
            return $no('invalid_request', 'A field was sent twice or is too long.');
        }
        if (($given['response_type'] ?? '') !== 'code') {
            return $no('unsupported_response_type', 'Only code is known here.');
        }
        if (($given['code_challenge_method'] ?? '') !== 'S256' || preg_match('~^[\w-]{43}$~D', $given['code_challenge'] ?? '') !== 1) {
            return $no('invalid_request', 'PKCE with S256 is needed.');
        }
        if (isset($given['resource']) && ! Oauth::isOurs($given['resource'])) {
            return $no('invalid_target', 'Tokens are only given for this panel.');
        }
        $asked = array_values(array_intersect(Level::ALL, explode(' ', $given['scope'] ?? '')));
        $id = Str::random(40);
        $all = array_filter((array) $request->session()->get('aiaccess', []), fn (array $one): bool => $one['until'] > time());
        $request->session()->put('aiaccess', array_slice($all, -4, null, true) + [$id => ['until' => time() + self::MINUTES * 60, 'user' => $user->id, 'program' => $program->id, 'client' => $program->client, 'redirect' => $redirect, 'state' => $state, 'challenge' => $given['code_challenge']]]);

        return $this->form($id, $program, $redirect, $user, count($asked) === 1 ? $asked[0] : 'look');
    }

    public function decide(Request $request): Answer
    {
        $id = $request->request->get('ask');
        $asks = (array) $request->session()->get('aiaccess', []);
        $ask = is_string($id) ? ($asks[$id] ?? null) : null;
        $user = $request->user();
        // Used once, whatever comes of it.
        unset($asks[(string) $id]);
        $request->session()->put('aiaccess', $asks);
        if ($ask === null || $ask['until'] < time() || $ask['user'] !== $user->id) {
            return $this->sorry('late', 409);
        }
        if (! Rules::on() || ! Rules::lets($user)) {
            return $this->sorry('off', 403);
        }
        $program = Program::query()->find($ask['program']);
        if ($program === null || $program->client !== $ask['client'] || ! $program->allows($ask['redirect'])) {
            return $this->sorry('late', 409);
        }
        if ($request->request->get('answer') !== 'yes') {
            return $this->away($ask['redirect'], ['error' => 'access_denied', 'error_description' => 'The person said no.'], $ask['state']);
        }
        $form = $request->request->all();
        $chosen = array_values(array_filter((array) ($form['servers'] ?? []), is_string(...)));
        $kinds = array_values(array_filter((array) ($form['kinds'] ?? []), is_string(...)));
        try {
            $connection = Connection::begin($user, 'sign', $program->name, $program->host(), $program->id, [
                'level' => is_string($form['level'] ?? null) ? $form['level'] : '', 'servers' => ($form['which'] ?? '') === 'all' ? null : $chosen,
                'off' => array_diff(array_keys(Level::GROUPS), $kinds), 'days' => (int) ($form['days'] ?? 1) ?: 1,
            ]);
        } catch (Trouble $trouble) {
            return $this->page('<h1>'.e(Rules::say('page_no')).'</h1><p>'.e($trouble->getMessage()).'</p>', $trouble->status);
        }
        $code = Token::make($connection, 'code', Token::CODE, ['client' => $program->client, 'redirect' => $ask['redirect'], 'challenge' => $ask['challenge']]);
        Note::write($user, 'connected', ['program' => $connection->name, 'level' => $connection->level]);

        return $this->away($ask['redirect'], ['code' => $code], $ask['state']);
    }

    /** @param array<string, string> $values */
    private function away(string $redirect, array $values, ?string $state): RedirectResponse
    {
        $values += ($state === null ? [] : ['state' => $state]) + ['iss' => Address::root()];

        return (new RedirectResponse($redirect.(str_contains($redirect, '?') ? '&' : '?').http_build_query($values, encoding_type: PHP_QUERY_RFC3986), 303, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']));
    }

    private function form(string $id, Program $program, string $redirect, User $user, string $wish): Response
    {
        $say = fn (string $key, array $values = []): string => e(Rules::say($key, $values));
        $highest = Level::highest($user);
        $wish = Level::lower($wish, $highest);
        $host = (string) parse_url($redirect, PHP_URL_HOST);
        $here = Address::isHere($host);
        $levels = '';
        foreach (Level::ALL as $level) {
            if (Level::has($highest, $level)) {
                $levels .= '<label class="pick"><input type="radio" name="level" value="'.$level.'"'.($level === $wish ? ' checked' : '').'><span><b>'.$say("level_$level").'</b><small>'.$say("level_{$level}_about").'</small></span></label>';
            }
        }
        $servers = $user->accessibleServers()->orderBy('servers.name')->limit(300)->get();
        $list = '';
        foreach ($servers as $server) {
            $list .= '<label class="tick"><input type="checkbox" name="servers[]" value="'.e($server->uuid).'"><span><bdi>'.e(Say::name($server->name, 100)).'</bdi></span></label>';
        }
        $kinds = '';
        foreach (Level::GROUPS as $group => $from) {
            if (Level::has($highest, $from)) {
                $kinds .= '<label class="tick from-'.$from.'"><input type="checkbox" name="kinds[]" value="'.$group.'" checked><span>'.$say("group_$group").'</span></label>';
            }
        }
        $most = Rules::number('days');
        $days = '';
        foreach (array_unique([min(1, $most), min(7, $most), min(30, $most), $most]) as $number) {
            $days .= '<option value="'.$number.'"'.($number === min(30, $most) ? ' selected' : '').'>'.$number.'</option>';
        }
        $from = $program->kind === 'document'
            ? $say('page_from', ['host' => $program->host()]) : $say('page_unknown');
        $body = '<h1>'.str_replace('%name%', '<bdi>'.e($program->name).'</bdi>', $say('page_title', ['name' => '%name%'])).'</h1>'
            .'<p class="soft">'.$say('page_you', ['user' => $user->username, 'panel' => Say::name((string) config('app.name'), 60)]).'</p>'
            .'<dl><dt>'.$say('page_who').'</dt><dd>'.$from.'</dd><dt>'.$say('page_back').'</dt><dd><bdi dir="ltr">'.e($host).'</bdi> '.($here ? $say('page_here') : '').'</dd></dl>'
            .'<p class="mind">'.$say($here ? 'page_mind_here' : 'page_mind').'</p>'
            .'<form method="post" action="'.e(Address::mcp()).'/authorize"><input type="hidden" name="_token" value="'.e(csrf_token()).'"><input type="hidden" name="ask" value="'.e($id).'">'
            .'<fieldset><legend>'.$say('page_level').'</legend>'.$levels.'</fieldset>'
            .'<fieldset><legend>'.$say('page_servers').'</legend><label class="pick"><input type="radio" name="which" value="all"'.($servers->isEmpty() ? ' checked' : '').'><span><b>'.$say('page_all').'</b><small>'.$say('page_all_about').'</small></span></label>'
            .($servers->isEmpty() ? '' : '<label class="pick"><input type="radio" name="which" value="some" checked><span><b>'.$say('page_some').'</b></span></label><div class="list some">'.$list.'</div>').'</fieldset>'
            .'<details><summary>'.$say('page_kinds').'</summary><div class="list">'.$kinds.'</div></details>'
            .'<label class="line"><span>'.$say('page_days').'</span><select name="days">'.$days.'</select></label>'
            .'<p class="soft">'.$say('page_end').'</p>'
            .'<div class="ends"><button name="answer" value="no" class="second">'.$say('page_refuse').'</button><button name="answer" value="yes" class="first">'.$say('page_allow').'</button></div></form>';
        $parts = parse_url($redirect);

        // An address in brackets cannot be named in such a rule.
        return $this->page($body, 200, str_starts_with($host, '[') ? 'http:' : ($parts['scheme'] ?? 'https').'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : ''));
    }

    private function sorry(string $why, int $status): Response
    {
        return $this->page('<h1>'.e(Rules::say('page_no')).'</h1><p>'.e(Rules::say("page_no_$why")).'</p>', $status);
    }

    private function page(string $body, int $status, string $target = ''): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $language = str_replace('_', '-', app()->getLocale());
        $scheme = 'dark';
        $theme = '';
        rescue(function () use (&$scheme, &$theme): void {
            $document = app(ThemeResolver::class)->document(request());
            $scheme = $document->scheme === 'light' ? 'light' : 'dark';
            $theme = str_replace('</', '<\\/', $document->style());
        }, report: false);
        $css = (string) file_get_contents(__DIR__.'/../resources/consent.css');
        $html = '<!DOCTYPE html><html lang="'.e($language).'" dir="'.(in_array(substr($language, 0, 2), ['ar', 'fa', 'he', 'ur'], true) ? 'rtl' : 'ltr').'" class="'.$scheme.'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'.e(Rules::say('page_name')).'</title><style nonce="'.$nonce.'">'.$css.$theme.'</style></head><body><main>'.$body.'</main></body></html>';

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Frame-Options' => 'DENY', 'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Opener-Policy' => 'same-origin',
            // The browser follows the answer of the form to the program, so its address has to be named here. It was checked before.
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-$nonce'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'".($target === '' ? '' : " $target"),
        ]);
    }
}
