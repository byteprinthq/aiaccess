<?php

declare(strict_types=1);

namespace AiAccess;

use Pterodactyl\Models\User;

/** The person at the panel, taking something back. No connection is needed for that, so it also works after one was ended. */
final class Person implements Stands
{
    public function __construct(private User $user) {}

    public function still(): void
    {
        $this->user = User::query()->find($this->user->id) ?? throw new No('This person is not there any more.', 'stopped');
    }

    public function user(): User
    {
        return $this->user;
    }

    public function mayPanel(): bool
    {
        return (bool) $this->user->root_admin;
    }
}
