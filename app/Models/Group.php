<?php

namespace App\Models;

use App\Actions\GenerateGroupCode;
use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/** @property string $public_code */
#[Fillable(['name', 'description'])]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (Group $group): void {
            if ($group->isDirty('public_code')) {
                throw new LogicException('Group codes cannot be changed.');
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
        return ['public_code'];
    }

    public function newUniqueId(): string
    {
        do {
            $code = app(GenerateGroupCode::class)->generate();
        } while (static::query()->where('public_code', $code)->exists());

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
                if (++$attempts >= 5 || ! static::query()->where('public_code', $this->public_code)->exists()) {
                    throw $exception;
                }
                $this->public_code = $this->newUniqueId();
            }
        }
    }

    public function coverUrl(): ?string
    {
        return $this->cover_path === null ? null : route('groups.cover', ['group' => $this, 'v' => substr(hash('sha256', $this->cover_path), 0, 12)]);
    }

    public function getRouteKeyName(): string
    {
        return 'public_code';
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<GameNight, $this> */
    public function gameNights(): HasMany
    {
        return $this->hasMany(GameNight::class);
    }

    /** @return HasMany<GroupJoinInvitation, $this> */
    public function joinInvitations(): HasMany
    {
        return $this->hasMany(GroupJoinInvitation::class);
    }

    /** @return HasMany<GroupMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class);
    }
}
