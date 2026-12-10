<?php

namespace App\Policies;

use App\Models\GameNightComment;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class GameNightCommentPolicy
{
    public function update(User $user, GameNightComment $comment): Response
    {
        $access = Gate::forUser($user)->inspect('discuss', $comment->gameNight);

        return $access->denied() ? $access : ($comment->user_id === $user->id ? Response::allow() : Response::deny());
    }

    public function delete(User $user, GameNightComment $comment): Response
    {
        $access = Gate::forUser($user)->inspect('view', $comment->gameNight);

        return $access->denied() ? $access : ($comment->user_id === $user->id || $comment->gameNight->host_id === $user->id ? Response::allow() : Response::deny());
    }
}
