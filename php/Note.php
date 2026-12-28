<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** Lines in the log of the person: a program was let in, changed, or sent away. */
final class Note
{
    /** @param array<string, string> $about */
    public static function write(User $user, string $what, array $about): void
    {
        rescue(fn () => Activity::event("user:aiaccess.$what")->actor($user)->subject($user)->property($about)->log());
    }
}
