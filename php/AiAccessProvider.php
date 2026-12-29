<?php

declare(strict_types=1);

namespace AiAccess;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

final class AiAccessProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        if (OwnRoutes::needed($this->id()) || request()->is('mcp', 'mcp/*', '.well-known/oauth-*')) {
            $this->registerRootRoutes($this->extensionPath('routes', 'mcp.php'));
            // Programs look for the sign-in here first. The panel gives no extension this place by itself, so the two names are added by hand.
            $this->app->booted(static function (): void {
                Route::middleware('throttle:extensions.root')->group(static function (): void {
                    Route::get('/.well-known/oauth-protected-resource/{path?}', [Oauth::class, 'resource'])->where('path', 'mcp');
                    Route::get('/.well-known/oauth-authorization-server', [Oauth::class, 'server']);
                });
            });
        }
        $this->registerCommands([TidyCommand::class]);
        $this->registerSchedule(fn (Schedule $schedule) => $schedule->call(TidyCommand::tidy(...))->everyTenMinutes()->when(TidyCommand::waits(...))->name('aiaccess:tidy')->withoutOverlapping(30));

        // What the panel writes into its log while a program works carries the name of the program.
        ActivityLog::creating(static function (ActivityLog $line): void {
            rescue(static fn () => Inside::mark($line));
        });
        // Whoever changes a password wants everybody else out, and programs are somebody else.
        User::updated(static function (User $user): void {
            if ($user->wasChanged('password')) {
                rescue(static fn () => Connection::query()->where('user_id', $user->id)->where('state', '!=', 'ended')->get()->each(static fn (Connection $one) => $one->end('password')));
            }
        });
        // Steps of a server that is gone tell nobody anything, and the old files in them are nobody's.
        Server::deleted(static function (Server $server): void {
            rescue(static fn () => Step::query()->where('server_id', $server->id)->update(['back' => null, 'answer' => null, 'asked' => null, 'server_id' => null]));
        });
        // By now the files are gone, so nothing of this extension is used in here.
        Event::listen(static function (ExtensionRemoved $event): void {
            if ($event->identifier === 'aiaccess') {
                foreach (['aiax_steps', 'aiax_tokens', 'aiax_connections', 'aiax_programs'] as $table) {
                    Schema::dropIfExists($table);
                }
                DB::table('migrations')->where('migration', 'like', '%_aiax_%')->delete();
            }
        });
        // The panel's activity page looks its lines up in its own language files.
        $loader = $this->app->make('translation.loader');
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
    }
}
