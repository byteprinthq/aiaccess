<?php

declare(strict_types=1);

namespace AiAccess;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** As long as the owner has not switched it on, there is nothing here: also no way to the sign-in of the panel, and no "signed out". */
final class Off
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Who is signed in gets a page that says so in words.
        return Rules::on() || ($request->user() !== null && $request->is('mcp/authorize')) ? $next($request) : new JsonResponse(['error' => 'not_found'], 404);
    }
}
