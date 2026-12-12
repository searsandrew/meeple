<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property BggCollectionStatus $bgg_collection_status
 * @property CarbonImmutable|null $bgg_collection_requested_at
 * @property CarbonImmutable|null $bgg_collection_synced_at
 * @property bool $email_game_night_reminders
 * @property bool $email_game_night_updates
 * @property int|null $onboarding_step
 * @property string|null $onboarding_track
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'bgg_import_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'email_game_night_reminders' => true,
        'email_game_night_updates' => true,
        'bgg_collection_status' => 'idle',
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'onboarding_step' => 'integer',
            'email_game_night_reminders' => 'boolean',
            'email_game_night_updates' => 'boolean',
            'password' => 'hashed',
            'bgg_collection_status' => BggCollectionStatus::class,
            'bgg_collection_requested_at' => 'immutable_datetime',
            'bgg_collection_synced_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<Friendship> */
    public function friendships(): Builder
    {
        return Friendship::query()->where(function (Builder $query): void {
            $query->where('user_id', $this->id)->orWhere('friend_id', $this->id);
        });
    }

    /** @return Builder<User> */
    public function friends(): Builder
    {
        return self::query()->where(function (Builder $query): void {
            $query->whereIn('id', Friendship::query()->select('friend_id')->where('user_id', $this->id)->whereNotNull('accepted_at'))
                ->orWhereIn('id', Friendship::query()->select('user_id')->where('friend_id', $this->id)->whereNotNull('accepted_at'));
        });
    }

    /** @return BelongsToMany<Game, $this> */
    public function collectionGames(): BelongsToMany
    {
        return $this->belongsToMany(Game::class)->withPivot('manually_owned')->orderBy('games.name')->orderBy('games.id');
    }

    public function collectionImportInProgress(): bool
    {
        return in_array($this->bgg_collection_status, [BggCollectionStatus::Queued, BggCollectionStatus::Processing, BggCollectionStatus::Waiting], true)
            && $this->bgg_collection_requested_at?->gt(now()->subMinutes(15));
    }

    /** @return HasMany<Group, $this> */
    public function ownedGroups(): HasMany
    {
        return $this->hasMany(Group::class, 'owner_id');
    }

    /** @return HasMany<GroupMembership, $this> */
    public function groupMemberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class);
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
