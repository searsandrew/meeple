<?php

namespace App\Actions;

use App\Models\Group;
use App\Models\User;
use App\Notifications\GroupInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InviteGroupMember
{
    public function byEmail(Group $group, User $actor, string $email): void
    {
        Gate::forUser($actor)->authorize('update', $group->fresh());
        $email = Str::lower(trim($email));
        Validator::make(['inviteEmail' => $email], ['inviteEmail' => ['required', 'email', 'max:255']])->validate();
        $this->limit($actor, 'inviteEmail');
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            throw ValidationException::withMessages(['inviteEmail' => __('Ask your friend to register first, then invite them using their account email.')]);
        }
        DB::transaction(function () use ($group, $actor, $user): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $group);
            $this->create($group, $user, 'inviteEmail');
        }, 5);
    }

    public function byFriend(Group $group, User $actor, int $friendId): void
    {
        DB::transaction(function () use ($group, $actor, $friendId): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $group);
            $friendship = $actor->friendships()->where('user_id', min($actor->id, $friendId))->where('friend_id', max($actor->id, $friendId))
                ->whereNotNull('accepted_at')->lockForUpdate()->first();
            $user = User::query()->whereNotNull('email_verified_at')->find($friendId);
            if ($friendship === null || $user === null) {
                throw ValidationException::withMessages(['friendId' => __('Choose a current, verified friend.')]);
            }
            $this->limit($actor, 'friendId');
            $this->create($group, $user, 'friendId');
        }, 5);
    }

    private function create(Group $group, User $user, string $field): void
    {
        if ($user->id === $group->owner_id) {
            throw ValidationException::withMessages([$field => __('You already own this group.')]);
        }
        $membership = $group->memberships()->firstOrCreate(['user_id' => $user->id]);
        if (! $membership->wasRecentlyCreated) {
            throw ValidationException::withMessages([$field => __('This person is already a member or has a pending invitation.')]);
        }
        $user->notify(new GroupInvitation($membership));
    }

    private function limit(User $actor, string $field): void
    {
        $key = 'group-invitations:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages([$field => __('Please wait a minute before sending more invitations.')]);
        }
        RateLimiter::hit($key, 60);
    }
}
