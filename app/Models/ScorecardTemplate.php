<?php

namespace App\Models;

use App\Actions\ScorecardLayouts;
use Database\Factories\ScorecardTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @phpstan-import-type Layout from ScorecardLayouts
 *
 * @property Layout $definition
 */
#[Fillable(['name', 'definition', 'description'])]
class ScorecardTemplate extends Model
{
    /** @use HasFactory<ScorecardTemplateFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['definition' => 'array', 'published_at' => 'immutable_datetime', 'revision' => 'integer'];
    }

    /** @param Builder<ScorecardTemplate> $query */
    #[Scope]
    protected function availableTo(Builder $query, User $user, ?int $groupId = null): void
    {
        $query->where(function (Builder $query) use ($user, $groupId): void {
            $query->whereNotNull('published_at')->orWhere('user_id', $user->id);
            if ($groupId !== null) {
                $query->orWhere('group_id', $groupId);
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<ScorecardTemplate, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_id');
    }

    /** @return HasMany<ScorecardRating, $this> */
    public function ratings(): HasMany
    {
        return $this->hasMany(ScorecardRating::class);
    }

    /** @return HasMany<ScorecardComment, $this> */
    public function comments(): HasMany
    {
        return $this->hasMany(ScorecardComment::class);
    }
}
