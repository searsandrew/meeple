<?php

namespace App\Actions;

use App\Models\ScorecardTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class BrowseScorecardDirectory
{
    /** @return Builder<ScorecardTemplate> */
    public function query(User $user, string $filter = 'published', string $search = ''): Builder
    {
        $query = ScorecardTemplate::query();
        if ($filter === 'mine') {
            $query->where('scorecard_templates.user_id', $user->id);
        } elseif ($filter === 'hidden') {
            $query->viewableBy($user);
        } else {
            $query->viewableBy($user)->where(fn (Builder $query) => $query->whereNotNull('scorecard_templates.published_at')->orWhereNotNull('scorecard_templates.group_id'));
        }
        $hidden = fn (Builder $query) => $query->where('users.id', $user->id);
        $filter === 'hidden' ? $query->whereHas('hiddenBy', $hidden) : $query->whereDoesntHave('hiddenBy', $hidden);
        $search = mb_substr(trim($search), 0, 150);
        if ($search !== '') {
            $query->where(fn (Builder $query) => $query->where('scorecard_templates.game_name', 'like', '%'.$search.'%')->orWhere('scorecard_templates.name', 'like', '%'.$search.'%'));
        }

        return $query;
    }
}
