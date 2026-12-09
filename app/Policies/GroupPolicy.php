<?php

namespace App\Policies;

use App\Models\Group;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class GroupPolicy
{
    public function view(User $user, Group $group): Response
    {
        return $group->owner_id === $user->id || $group->memberships()
            ->whereBelongsTo($user)->whereNotNull('accepted_at')->exists()
                ? Response::allow()
                : Response::denyAsNotFound();
    }

    public function update(User $user, Group $group): bool
    {
        return $group->owner_id === $user->id;
    }
}
