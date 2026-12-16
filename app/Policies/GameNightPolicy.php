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
        return $gameNight->trashed() ? Response::denyAsNotFound() : Gate::forUser($user)->inspect('view', $gameNight->group);
    }

    public function respond(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        $invitation = $gameNight->invitations()->whereBelongsTo($user)->first();

        return $gameNight->host_id !== $user->id && $gameNight->canceled_at === null && $gameNight->starts_at->isFuture()
            && $invitation?->status !== RsvpStatus::Revoked && ($invitation !== null || $gameNight->open_to_group)
                ? Response::allow()
                : Response::deny();
    }

    public function discuss(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);

        return $access->denied() ? $access : ($gameNight->canceled_at === null ? Response::allow() : Response::deny());
    }

    public function contributeFood(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        return $gameNight->canceled_at === null && $gameNight->starts_at->isFuture()
            && ($gameNight->host_id === $user->id || $gameNight->invitations()->whereBelongsTo($user)->where('status', RsvpStatus::Going)->exists())
                ? Response::allow()
                : Response::deny();
    }

    public function logPlays(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        return $gameNight->host_id === $user->id && $gameNight->canceled_at === null && $gameNight->starts_at->lte(now())
            ? Response::allow() : Response::deny();
    }

    public function editGames(User $user, GameNight $gameNight): Response
    {
        $access = $this->view($user, $gameNight);
        if ($access->denied()) {
            return $access;
        }

        return $gameNight->host_id === $user->id && $gameNight->canceled_at === null
            && ($gameNight->starts_at->isFuture() || $gameNight->games_editing_unlocked)
                ? Response::allow() : Response::deny();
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
