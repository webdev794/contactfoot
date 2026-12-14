<?php

namespace App\Policies;

use App\Models\CareerEntry;
use App\Models\User;

class CareerEntryPolicy
{
    public function update(User $user, CareerEntry $entry): bool
    {
        return $entry->playerProfile->user_id === $user->id;
    }

    public function delete(User $user, CareerEntry $entry): bool
    {
        return $entry->playerProfile->user_id === $user->id;
    }
}
