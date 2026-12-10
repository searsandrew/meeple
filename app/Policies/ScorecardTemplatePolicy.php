<?php

namespace App\Policies;

use App\Models\Group;
use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

class ScorecardTemplatePolicy
{
    public function view(User $user, ScorecardTemplate $template): Response
    {
        $group = $template->group_id === null ? null : Group::query()->find($template->group_id);
        $allowed = $template->published_at !== null || $template->user_id === $user->id || ($group !== null && Gate::forUser($user)->allows('view', $group));

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, ScorecardTemplate $template): Response
    {
        if ($template->user_id === $user->id) {
            return Response::allow();
        }

        return $this->view($user, $template)->denied() ? Response::denyAsNotFound() : Response::deny();
    }

    public function review(User $user, ScorecardTemplate $template): bool
    {
        return $template->published_at !== null;
    }
}
