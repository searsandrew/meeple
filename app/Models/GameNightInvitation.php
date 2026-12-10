<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GameNightInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property RsvpStatus $status
 * @property CarbonImmutable|null $waitlisted_at
 * @property CarbonImmutable|null $offer_expires_at
 */
#[Fillable(['user_id', 'status', 'waitlisted_at', 'offer_expires_at', 'offer_token', 'queue_position'])]
class GameNightInvitation extends Model
{
    /** @use HasFactory<GameNightInvitationFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => RsvpStatus::class,
            'queue_position' => 'integer',
            'waitlisted_at' => 'immutable_datetime',
            'offer_expires_at' => 'immutable_datetime',
        ];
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
