<?php

namespace App\Models;

use Database\Factories\ScorecardEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property list<string>|null $scores
 * @property list<string>|null $inputs
 */
#[Fillable(['scores', 'tie_value'])]
class ScorecardEntry extends Model
{
    /** @use HasFactory<ScorecardEntryFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['inputs' => 'array', 'scores' => 'array', 'tie_value' => 'integer', 'revision' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Scorecard, $this> */
    public function scorecard(): BelongsTo
    {
        return $this->belongsTo(Scorecard::class);
    }
}
