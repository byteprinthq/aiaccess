<?php

use AiAccess\Consent;
use AiAccess\Mcp;
use AiAccess\Oauth;
use AiAccess\Off;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\RequireTwoFactorAuthentication;

// /mcp. For programs: no session and no cookies are read here, only what stands behind "Bearer". Each of them has its own limits.
Route::withoutMiddleware(['web', 'throttle:extensions.root'])->group(function (): void {
    Route::post('/', [Mcp::class, 'post']);
    Route::match(['get', 'delete'], '/', [Mcp::class, 'other']);
    Route::post('/token', [Oauth::class, 'token']);
    Route::post('/register', [Oauth::class, 'register']);
    Route::post('/revoke', [Oauth::class, 'revoke'])->middleware(Off::class);
});
// The same as under /.well-known, for panels whose web server closes every address that begins with a dot.
Route::withoutMiddleware('web')->group(function (): void {
    Route::get('/resource', [Oauth::class, 'resource']);
    Route::get('/server', [Oauth::class, 'server']);
});
// For the person, in the browser.
Route::middleware([Off::class, 'auth', 'auth.session', RequireTwoFactorAuthentication::class, Consent::class])->group(function (): void {
    Route::get('/authorize', [Consent::class, 'show']);
    Route::post('/authorize', [Consent::class, 'decide']);
});
