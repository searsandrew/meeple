<?php

namespace App\Actions;

use App\Models\Friendship;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ManageFriendships
{
    public function request(User $actor, int $friendId): void
    {
        if ($actor->id === $friendId) {
            throw ValidationException::withMessages(['friendship' => __('You cannot send yourself a friend request.')]);
        }
        DB::transaction(function () use ($actor, $friendId): void {
            $this->lockUsers($actor->id, $friendId);
            User::query()->whereNotNull('email_verified_at')->findOrFail($friendId);
            $existing = $actor->friendships()->where('user_id', min($actor->id, $friendId))->where('friend_id', max($actor->id, $friendId))->first();
            if ($existing !== null) {
                throw ValidationException::withMessages(['friendship' => $existing->accepted_at !== null
                    ? __('You are already friends.')
                    : ($existing->requested_by === $actor->id ? __('Your friend request is already pending.') : __('This player already sent you a request. Accept it from Incoming requests.'))]);
            }
            $key = 'friend-requests:'.$actor->id;
            $pairKey = 'friend-request-pair:'.$actor->id.':'.$friendId;
            if (RateLimiter::tooManyAttempts($key, 10) || RateLimiter::tooManyAttempts($pairKey, 1)) {
                throw ValidationException::withMessages(['friendship' => __('Please wait before sending more requests. You can request the same player once every 24 hours.')]);
            }
            RateLimiter::hit($key, 60);
            RateLimiter::hit($pairKey, 86400);
            $friendship = new Friendship;
            $friendship->firstUser()->associate(min($actor->id, $friendId));
            $friendship->secondUser()->associate(max($actor->id, $friendId));
            $friendship->requester()->associate($actor);
            $friendship->save();
        }, 5);
    }

    public function accept(User $actor, int $friendshipId): void
    {
        $this->change($actor, $friendshipId, 'accept');
    }

    public function decline(User $actor, int $friendshipId): void
    {
        $this->change($actor, $friendshipId, 'decline');
    }

    public function cancel(User $actor, int $friendshipId): void
    {
        $this->change($actor, $friendshipId, 'cancel');
    }

    public function remove(User $actor, int $friendshipId): void
    {
        $this->change($actor, $friendshipId, 'remove');
    }

    private function change(User $actor, int $friendshipId, string $operation): void
    {
        DB::transaction(function () use ($actor, $friendshipId, $operation): void {
            $friendship = $actor->friendships()->findOrFail($friendshipId);
            $this->lockUsers($friendship->user_id, $friendship->friend_id);
            $query = $actor->friendships()->whereKey($friendshipId);
            if ($operation === 'remove') {
                $query->whereNotNull('accepted_at');
            } else {
                $query->whereNull('accepted_at')->where('requested_by', $operation === 'cancel' ? '=' : '!=', $actor->id);
            }
            $friendship = $query->lockForUpdate()->firstOrFail();
            if ($operation === 'accept') {
                $friendship->accepted_at = now();
                $friendship->save();
            } else {
                $friendship->delete();
            }
        }, 5);
    }

    private function lockUsers(int $firstId, int $secondId): void
    {
        $users = User::query()->whereIn('id', [$firstId, $secondId])->orderBy('id')->lockForUpdate()->get();
        abort_unless($users->count() === 2, 404);
    }
}
