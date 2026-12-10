<?php

namespace App\Policies;

use App\Models\GameNightFoodItem;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class GameNightFoodItemPolicy
{
    public function update(User $user, GameNightFoodItem $item): Response
    {
        $access = Gate::forUser($user)->inspect('contributeFood', $item->gameNight);

        return $access->denied() ? $access : ($item->gameNight->host_id === $user->id || ($item->user_id === $user->id && ($item->claimed_by_id === null || $item->claimed_by_id === $user->id))
            ? Response::allow() : Response::deny());
    }

    public function delete(User $user, GameNightFoodItem $item): Response
    {
        return $this->update($user, $item);
    }

    public function release(User $user, GameNightFoodItem $item): Response
    {
        $access = Gate::forUser($user)->inspect('contributeFood', $item->gameNight);

        return $access->denied() ? $access : ($item->claimed_by_id === $user->id || $item->gameNight->host_id === $user->id ? Response::allow() : Response::deny());
    }
}
