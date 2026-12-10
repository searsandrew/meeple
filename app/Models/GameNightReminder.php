<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GameNightReminderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property CarbonImmutable $starts_at */
#[Fillable(['user_id', 'starts_at'])]
class GameNightReminder extends Model
{
    /** @use HasFactory<GameNightReminderFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<GameNight, $this> */
    public function gameNight(): BelongsTo
    {
        return $this->belongsTo(GameNight::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
