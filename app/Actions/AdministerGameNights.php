<?php

namespace App\Actions;

use App\Models\AdminAuditLog;
use App\Models\GameNight;
use App\Models\GameNightSeries;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AdministerGameNights
{
    public function run(User $admin, int $eventId, string $operation, string $reason): void
    {
        Gate::forUser($admin)->authorize('administer-support');
        $data = Validator::make(['operation' => $operation, 'reason' => trim($reason)], [
            'operation' => ['required', 'in:unlock,relock,remove'], 'reason' => ['required', 'string', 'min:5', 'max:500'],
        ])->validate();
        DB::transaction(function () use ($admin, $eventId, $data): void {
            $reference = GameNight::query()->findOrFail($eventId);
            if ($reference->series_id !== null) {
                GameNightSeries::query()->whereKey($reference->series_id)->lockForUpdate()->firstOrFail();
            }
            $event = GameNight::query()->with('group')->lockForUpdate()->findOrFail($eventId);
            $before = $event->games_editing_unlocked;
            if ($data['operation'] !== 'remove' && ($event->canceled_at !== null || $before === ($data['operation'] === 'unlock'))) {
                throw ValidationException::withMessages(['nightOperation' => __('This game night is canceled or already has that editing setting. Refresh and choose another action.')]);
            }
            $event->games_editing_unlocked = $data['operation'] === 'unlock';
            if ($data['operation'] === 'remove') {
                $event->canceled_at ??= now();
                $event->is_exception = $event->series_id !== null || $event->is_exception;
                $event->calendar_sequence++;
                $event->save();
                app(GameNightAttendance::class)->reconcile($event, offerSeats: false);
                $event->delete();
            } else {
                $event->save();
            }
            AdminAuditLog::query()->create(['actor_id' => $admin->id, 'user_id' => $event->host_id,
                'action' => 'game_night_'.$data['operation'], 'reason' => $data['reason'],
                'details' => ['game_night_id' => $event->id, 'title' => $event->title, 'group' => $event->group->name,
                    'starts_at' => $event->starts_at->toIso8601String(), 'timezone' => $event->timezone, 'before_unlocked' => $before,
                    'after_unlocked' => $event->games_editing_unlocked, 'removed' => $event->trashed()]]);
        }, 5);
    }
}
