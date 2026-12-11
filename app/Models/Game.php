<?php

namespace App\Models;

use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['bgg_id', 'name', 'year_published', 'thumbnail_url', 'min_players', 'max_players', 'playing_time', 'owner_id', 'name_key'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    public function bggUrl(): ?string
    {
        return $this->bgg_id === null ? null : 'https://boardgamegeek.com/boardgame/'.$this->bgg_id;
    }

    /** @return BelongsToMany<GameNight, $this> */
    public function gameNights(): BelongsToMany
    {
        return $this->belongsToMany(GameNight::class);
    }

    /** @param Builder<Game> $query */
    #[Scope]
    protected function availableTo(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user): void {
            $query->whereNotNull('bgg_id')->orWhere('owner_id', $user->id)
                ->orWhereHas('gameNights', fn (Builder $query) => $query->visibleTo($user));
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bgg_id' => 'integer',
            'year_published' => 'integer',
            'min_players' => 'integer',
            'max_players' => 'integer',
            'playing_time' => 'integer',
        ];
    }
}
