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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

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

    public static function gameKey(string $name): string
    {
        return hash('sha256', mb_strtolower(Str::squish($name)));
    }

    protected static function booted(): void
    {
        static::saving(function (ScorecardTemplate $template): void {
            $template->game_key = self::gameKey($template->game_name);
            if ($template->game_id === null) {
                $template->game_id = Game::query()->whereNotNull('bgg_id')->whereRaw('LOWER(name) = ?', [mb_strtolower(Str::squish($template->game_name))])->orderBy('id')->value('id');
            }
        });
    }

    /** @return BelongsTo<Game, $this> */
    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function hiddenBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'hidden_scorecard_templates')->withTimestamps();
    }

    /** @param Builder<ScorecardTemplate> $query */
    #[Scope]
    protected function viewableBy(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user): void {
            $query->whereNotNull('scorecard_templates.published_at')->orWhere('scorecard_templates.user_id', $user->id)
                ->orWhereHas('group', fn (Builder $query) => $query->where('owner_id', $user->id)->orWhereHas('memberships', fn (Builder $query) => $query->where('user_id', $user->id)->whereNotNull('accepted_at')));
        });
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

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
