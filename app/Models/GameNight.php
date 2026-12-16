<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GameNightFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $canceled_at
 */
#[Fillable(['title', 'description', 'location', 'games', 'capacity', 'starts_at', 'ends_at', 'timezone', 'scheduled_date', 'is_exception', 'canceled_at', 'open_to_group'])]
class GameNight extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = ['calendar_sequence' => 0, 'open_to_group' => false];

    /** @use HasFactory<GameNightFactory> */
    use HasFactory;

    use SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (GameNight $gameNight): void {
            $gameNight->calendar_uid = Str::uuid()->toString();
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'games_editing_unlocked' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'is_exception' => 'boolean',
            'capacity' => 'integer',
            'open_to_group' => 'boolean',
            'calendar_sequence' => 'integer',
        ];
    }

    /** @return HasMany<Scorecard, $this> */
    public function scorecards(): HasMany
    {
        return $this->hasMany(Scorecard::class);
    }

    /** @return HasMany<GamePlay, $this> */
    public function plays(): HasMany
    {
        return $this->hasMany(GamePlay::class);
    }

    /** @return Collection<int, User> */
    public function eligiblePlayers(): Collection
    {
        $memberIds = $this->group->memberships()->whereNotNull('accepted_at')->pluck('user_id')->push($this->group->owner_id);
        $goingIds = $this->invitations()->where('status', RsvpStatus::Going)->whereIn('user_id', $memberIds)->pluck('user_id')->push($this->host_id);

        return User::query()->whereIn('id', $goingIds)->orderBy('name')->orderBy('id')->get();
    }

    /** @return HasMany<GameNightComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(GameNightComment::class)->chaperone('gameNight');
    }

    /** @return HasMany<GameNightFoodItem, $this> */
    public function foodItems(): HasMany
    {
        return $this->hasMany(GameNightFoodItem::class)->chaperone('gameNight');
    }

    /** @return HasMany<GameNightReminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(GameNightReminder::class);
    }

    /** @return HasMany<GameNightInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(GameNightInvitation::class);
    }

    /** @return BelongsToMany<Game, $this> */
    public function selectedGames(): BelongsToMany
    {
        return $this->belongsToMany(Game::class)->orderBy('games.name')->orderBy('games.id');
    }

    public function gameNames(): string
    {
        return collect([$this->games, ...$this->selectedGames->pluck('name')->all()])->filter()->implode("\n");
    }

    public function reservedSeats(): int
    {
        return 1 + $this->invitations()->whereIn('status', [RsvpStatus::Going, RsvpStatus::Offered])->count();
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return BelongsTo<User, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    /** @return BelongsTo<GameNightSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(GameNightSeries::class, 'series_id');
    }

    /** @param Builder<GameNight> $query */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->whereHas('group', function (Builder $query) use ($user): void {
            $query->where('owner_id', $user->id)->orWhereHas('memberships', function (Builder $query) use ($user): void {
                $query->whereBelongsTo($user)->whereNotNull('accepted_at');
            });
        });
    }
}
