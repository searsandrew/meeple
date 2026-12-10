<?php

namespace App\Models;

use Database\Factories\GamePlayParticipantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'score', 'is_winner'])]
class GamePlayParticipant extends Model
{
    /** @use HasFactory<GamePlayParticipantFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['score' => 'decimal:2', 'is_winner' => 'boolean'];
    }

    /** @return BelongsTo<GamePlay, $this> */
    public function gamePlay(): BelongsTo
    {
        return $this->belongsTo(GamePlay::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
