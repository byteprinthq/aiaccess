<?php

use AiAccess\ServerController;
use AiAccess\Speak;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\Api\Admin\RequireSessionAuthentication;

// /api/client/servers/{server}/extensions/aiaccess. The panel lets every person of a server through; what each of them sees is decided inside.
Route::middleware([RequireSessionAuthentication::class, Speak::class])->group(function (): void {
    Route::get('/', [ServerController::class, 'show']);
});
