<?php

namespace App\Models;

use Database\Factories\GameNightFoodItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name', 'notes'])]
class GameNightFoodItem extends Model
{
    /** @use HasFactory<GameNightFoodItemFactory> */
    use HasFactory;

    /** @return BelongsTo<GameNight, $this> */
    public function gameNight(): BelongsTo
    {
        return $this->belongsTo(GameNight::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function claimant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by_id');
    }
}
