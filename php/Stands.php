<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\User;

/** In whose name the panel is asked, and whether that still holds. */
interface Stands
{
    /** Throws No when it does not hold any more. */
    public function still(): void;

    public function user(): User;

    public function mayPanel(): bool;
}
