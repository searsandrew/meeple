<?php

namespace App\Models;

use App\Actions\ScorecardLayouts;
use Carbon\CarbonImmutable;
use Database\Factories\ScorecardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-import-type Layout from ScorecardLayouts
 *
 * @property Layout $definition
 * @property CarbonImmutable $played_at
 * @property CarbonImmutable|null $finalized_at
 */
#[Fillable(['game_name', 'definition', 'played_at'])]
class Scorecard extends Model
{
    /** @use HasFactory<ScorecardFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['definition' => 'array', 'played_at' => 'immutable_datetime', 'finalized_at' => 'immutable_datetime', 'revision' => 'integer'];
    }

    /** @return BelongsTo<GameNight, $this> */
    public function gameNight(): BelongsTo
    {
        return $this->belongsTo(GameNight::class);
    }

    /** @return BelongsTo<GamePlay, $this> */
    public function gamePlay(): BelongsTo
    {
        return $this->belongsTo(GamePlay::class);
    }

    /** @return HasMany<ScorecardEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ScorecardEntry::class)->orderBy('id');
    }
}
