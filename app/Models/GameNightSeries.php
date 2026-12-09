<?php

namespace App\Models;

use Database\Factories\GameNightSeriesFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['frequency', 'first_date', 'repeat_until', 'weekday', 'week_of_month', 'timezone'])]
class GameNightSeries extends Model
{
    /** @use HasFactory<GameNightSeriesFactory> */
    use HasFactory;

    /** @return HasMany<GameNight, $this> */
    public function gameNights(): HasMany
    {
        return $this->hasMany(GameNight::class, 'series_id');
    }
}
