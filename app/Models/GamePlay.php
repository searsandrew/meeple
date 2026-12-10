<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GamePlayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property PlayOutcome $outcome
 * @property CarbonImmutable $played_at
 */
#[Fillable(['game_name', 'played_at', 'outcome', 'notes'])]
class GamePlay extends Model
{
    /** @use HasFactory<GamePlayFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['played_at' => 'immutable_datetime', 'outcome' => PlayOutcome::class, 'revision' => 'integer'];
    }

    /** @return BelongsTo<GameNight, $this> */
    public function gameNight(): BelongsTo
    {
        return $this->belongsTo(GameNight::class);
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return HasOne<Scorecard, $this> */
    public function scorecard(): HasOne
    {
        return $this->hasOne(Scorecard::class);
    }

    /** @return HasMany<GamePlayParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(GamePlayParticipant::class)->orderBy('id');
    }
}
