<?php

namespace App\Actions;

use App\Models\GameNight;
use App\Models\GameNightComment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ManageGameNightComments
{
    public function create(GameNight $gameNight, User $user, string $body): void
    {
        DB::transaction(function () use ($gameNight, $user, $body): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('discuss', $event);
            $body = trim($body);
            Validator::make(['commentBody' => $body], ['commentBody' => ['required', 'string', 'max:4000']])->validate();
            $key = 'game-night-comments:'.$user->id;
            if (RateLimiter::tooManyAttempts($key, 20)) {
                throw ValidationException::withMessages(['commentBody' => __('Please wait a minute before posting more comments.')]);
            }
            RateLimiter::hit($key, 60);
            $comment = new GameNightComment(['body' => $body]);
            $comment->gameNight()->associate($event);
            $comment->author()->associate($user);
            $comment->save();
        }, 5);
    }

    public function update(GameNight $gameNight, User $user, int $commentId, string $body): void
    {
        DB::transaction(function () use ($gameNight, $user, $commentId, $body): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('view', $event);
            $comment = $event->comments()->findOrFail($commentId);
            Gate::forUser($user)->authorize('update', $comment);
            $body = trim($body);
            Validator::make(['editBody' => $body], ['editBody' => ['required', 'string', 'max:4000']])->validate();
            if ($comment->body !== $body) {
                $comment->update(['body' => $body, 'edited_at' => now()]);
            }
        }, 5);
    }

    public function delete(GameNight $gameNight, User $user, int $commentId): void
    {
        DB::transaction(function () use ($gameNight, $user, $commentId): void {
            $event = GameNight::query()->lockForUpdate()->findOrFail($gameNight->id);
            Gate::forUser($user)->authorize('view', $event);
            $comment = $event->comments()->findOrFail($commentId);
            Gate::forUser($user)->authorize('delete', $comment);
            $comment->delete();
        }, 5);
    }
}
