<?php

use AiAccess\AccountController as Account;
use AiAccess\AdminController as Admin;
use AiAccess\Speak;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;

// /api/admin/extensions/aiaccess, for administrators in a signed-in browser.
Route::middleware([RequireSessionAuthentication::class, Speak::class])->group(function (): void {
    Route::get('/', [Admin::class, 'show']);
    Route::put('/', [Admin::class, 'save']);
    Route::get('/steps', [Admin::class, 'steps']);
    Route::post('/end', [Admin::class, 'endAll']);
    Route::delete('/connections/{connection}', [Admin::class, 'end'])->whereUuid('connection');
    // Steps on the panel itself are pressed here, because the panel asks its administration in another way than its servers.
    Route::post('/steps/{step}/press', [Account::class, 'press'])->whereUuid('step');
    Route::post('/steps/{step}/back', [Account::class, 'back'])->whereUuid('step');
});
