<?php

namespace App\Actions;

use App\Models\Group;
use App\Models\User;
use App\Notifications\GroupInvitation;
use App\Notifications\GroupMemberAdded;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InviteGroupMember
{
    public function byEmail(Group $group, User $actor, string $email): bool
    {
        Gate::forUser($actor)->authorize('update', $group->fresh());
        $email = Str::lower(trim($email));
        Validator::make(['inviteEmail' => $email], ['inviteEmail' => ['required', 'email', 'max:255']])->validate();
        $this->limit($actor, 'inviteEmail');
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            app(SendGroupSignupInvitation::class)->send($group, $actor, $email);

            return false;
        }

        return DB::transaction(function () use ($group, $actor, $user, $email): bool {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $group);
            $addImmediately = $this->isVerifiedFriend($actor, $user);
            if (! $addImmediately && $group->joinInvitations()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['inviteEmail' => __('An invitation has already been sent to this email. Use Resend in the group’s email invitations.')]);
            }
            $this->create($group, $user, 'inviteEmail', $addImmediately);

            return $addImmediately;
        }, 5);
    }

    public function byFriend(Group $group, User $actor, int $friendId): void
    {
        DB::transaction(function () use ($group, $actor, $friendId): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $group);
            $user = User::query()->find($friendId);
            if ($user === null || ! $this->isVerifiedFriend($actor, $user)) {
                throw ValidationException::withMessages(['friendId' => __('Choose a current, verified friend.')]);
            }
            $this->limit($actor, 'friendId');
            $this->create($group, $user, 'friendId', true);
        }, 5);
    }

    private function isVerifiedFriend(User $actor, User $user): bool
    {
        return $user->hasVerifiedEmail() && $actor->friendships()
            ->where('user_id', min($actor->id, $user->id))->where('friend_id', max($actor->id, $user->id))
            ->whereNotNull('accepted_at')->lockForUpdate()->first() !== null;
    }

    private function create(Group $group, User $user, string $field, bool $addImmediately): void
    {
        if ($user->id === $group->owner_id) {
            throw ValidationException::withMessages([$field => __('You already own this group.')]);
        }
        $membership = $group->memberships()->firstOrCreate(['user_id' => $user->id], ['accepted_at' => $addImmediately ? now() : null]);
        if (! $membership->wasRecentlyCreated) {
            throw ValidationException::withMessages([$field => __('This person is already a member or has a pending invitation.')]);
        }
        if ($addImmediately) {
            $group->joinInvitations()->where('email', Str::lower($user->email))->whereNull('accepted_at')
                ->update(['accepted_at' => now(), 'accepted_by' => $user->id]);
        }
        $user->notify($addImmediately ? new GroupMemberAdded($membership) : new GroupInvitation($membership));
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
