<?php

namespace App\Policies;

use App\Models\Scorecard;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class ScorecardPolicy
{
    public function view(User $user, Scorecard $scorecard): Response
    {
        return $scorecard->gameNight === null ? Response::denyAsNotFound() : Gate::forUser($user)->inspect('view', $scorecard->gameNight);
    }

    public function manage(User $user, Scorecard $scorecard): Response
    {
        return $scorecard->gameNight === null ? Response::denyAsNotFound() : Gate::forUser($user)->inspect('logPlays', $scorecard->gameNight);
    }

    public function enterScores(User $user, Scorecard $scorecard): Response
    {
        $access = $this->view($user, $scorecard);
        if ($access->denied()) {
            return $access;
        }

        return $scorecard->finalized_at === null && $scorecard->gameNight->canceled_at === null
            && $scorecard->gameNight->starts_at->lte(now())
            && ($scorecard->gameNight->host_id === $user->id || $scorecard->entries()->where('user_id', $user->id)->exists())
                ? Response::allow() : Response::deny();
    }
}
