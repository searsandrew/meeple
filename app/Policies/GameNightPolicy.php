<?php

namespace App\Policies;

use App\Models\GameNight;
use App\Models\Group;
use App\Models\RsvpStatus;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class GameNightPolicy
{
    public function create(User $user, Group $group): Response
    {
        return Gate::forUser($user)->inspect('view', $group);
    }

    public function view(User $user, GameNight $gameNight): Response
    {
        return Gate::forUser($user)->inspect('view', $gameNight->group);
    }

    public function respond(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        return $gameNight->host_id !== $user->id && $gameNight->canceled_at === null && $gameNight->starts_at->isFuture()
            && $gameNight->invitations()->whereBelongsTo($user)->where('status', '!=', RsvpStatus::Revoked)->exists()
                ? Response::allow()
                : Response::deny();
    }

    public function update(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        return $gameNight->host_id === $user->id && $gameNight->canceled_at === null && $gameNight->starts_at->isFuture()
            ? Response::allow()
            : Response::deny();
    }
}
