<?php

namespace App\Models;

use Database\Factories\AdminAuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['actor_id', 'user_id', 'support_request_id', 'action', 'reason', 'details'])]
class AdminAuditLog extends Model
{
    /** @use HasFactory<AdminAuditLogFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function label(): string
    {
        return match ($this->action) {
            'game_night_unlock' => __('Game-night game editing unlocked'),
            'game_night_relock' => __('Game-night game editing locked'),
            'game_night_remove' => __('Game night removed'),
            'game_night_games_changed' => __('Planned games changed under admin override'),
            'import_reset' => __('Collection import reset'),
            'import_retry' => __('Collection import retried'),
            'support_status_changed' => __('Support request status changed'),
            'admin_granted' => __('Admin access granted'),
            'admin_revoked' => __('Admin access revoked'),
            default => $this->action,
        };
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
