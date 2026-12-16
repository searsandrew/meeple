<?php

namespace App\Models;

use App\Actions\GeneratePlayerCode;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;

/**
 * @property BggCollectionStatus $bgg_collection_status
 * @property CarbonImmutable|null $bgg_collection_requested_at
 * @property CarbonImmutable|null $bgg_collection_synced_at
 * @property bool $email_game_night_reminders
 * @property bool $email_game_night_updates
 * @property int|null $onboarding_step
 * @property string|null $onboarding_track
 * @property int $avatar_revision
 * @property AvatarSource $avatar_source
 * @property string|null $avatar_identifier
 * @property string|null $avatar_upload_path
 * @property bool $share_email_with_friends
 * @property string $player_code
 * @property CarbonImmutable|null $last_active_at
 * @property bool $is_admin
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
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'last_active_at', 'bgg_import_token', 'avatar_identifier', 'avatar_upload_path'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'email_game_night_reminders' => true,
        'email_game_night_updates' => true,
        'bgg_collection_status' => 'idle',
        'is_admin' => false,
        'avatar_source' => 'auto',
        'avatar_revision' => 0,
        'share_email_with_friends' => false,
    ];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('player_code')) {
                throw new LogicException('Player codes cannot be changed.');
            }
        });
    }

    public function usesUniqueIds(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['player_code'];
    }

    public function newUniqueId(): string
    {
        do {
            $code = app(GeneratePlayerCode::class)->generate();
        } while (static::query()->where('player_code', $code)->exists());

        return $code;
    }

    /** @param Builder<static> $query */
    protected function performInsert(Builder $query): bool
    {
        $attempts = 0;
        while (true) {
            try {
                return $query->getConnection()->transaction(fn (): bool => parent::performInsert($query));
            } catch (UniqueConstraintViolationException $exception) {
                if (++$attempts >= 5 || ! static::query()->where('player_code', $this->player_code)->exists()) {
                    throw $exception;
                }
                $this->player_code = $this->newUniqueId();
            }
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_admin' => 'boolean',
            'last_active_at' => 'immutable_datetime',
            'avatar_source' => AvatarSource::class,
            'share_email_with_friends' => 'boolean',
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

    public function avatarUrl(): ?string
    {
        return filled($this->player_code) ? route('avatars.show', ['user' => $this->player_code, 'v' => $this->avatar_revision]) : null;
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
