<?php

use AiAccess\AccountController as Account;
use AiAccess\Speak;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;

// /api/client/extensions/aiaccess. Only a signed-in browser: a key of the panel must not make another key, nor press for a person.
Route::middleware([RequireSessionAuthentication::class, Speak::class])->group(function (): void {
    Route::get('/', [Account::class, 'show']);
    Route::get('/here', [Account::class, 'here']);
    Route::get('/steps', [Account::class, 'steps']);
    Route::get('/steps/{step}', [Account::class, 'step'])->whereUuid('step');
    Route::post('/steps/{step}/press', [Account::class, 'press'])->whereUuid('step');
    Route::post('/steps/{step}/refuse', [Account::class, 'refuse'])->whereUuid('step');
    Route::post('/steps/{step}/back', [Account::class, 'back'])->whereUuid('step');
    Route::post('/keys', [Account::class, 'key']);
    Route::put('/connections/{connection}', [Account::class, 'change'])->whereUuid('connection');
    Route::delete('/connections/{connection}', [Account::class, 'end'])->whereUuid('connection');
});
