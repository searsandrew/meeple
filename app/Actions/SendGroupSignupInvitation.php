<?php

namespace App\Actions;

use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\User;
use App\Notifications\GroupSignupInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SendGroupSignupInvitation
{
    public function send(Group $group, User $actor, string $email, bool $resend = false): void
    {
        Gate::forUser($actor)->authorize('update', $group->fresh());
        $email = Str::lower(trim($email));
        Validator::make(['inviteEmail' => $email], ['inviteEmail' => ['required', 'email', 'max:255']])->validate();
        DB::transaction(function () use ($group, $actor, $email, $resend): void {
            $group = Group::query()->lockForUpdate()->findOrFail($group->id);
            Gate::forUser($actor)->authorize('update', $group);
            $invitation = $group->joinInvitations()->lockForUpdate()->firstOrNew(['email' => $email]);
            if ($invitation->exists && $invitation->available() && ! $resend) {
                throw ValidationException::withMessages(['inviteEmail' => __('An invitation has already been sent to this email. Use Resend in the group’s email invitations.')]);
            }
            if ($invitation->exists && $invitation->accepted_at !== null && $group->memberships()->where('user_id', $invitation->accepted_by)->whereNotNull('accepted_at')->exists()) {
                throw ValidationException::withMessages(['inviteEmail' => __('This person is already a member of this group.')]);
            }
            $token = Str::random(64);
            $invitation->inviter()->associate($actor);
            $invitation->token_hash = hash('sha256', $token);
            $invitation->expires_at = now()->addDays(7);
            $invitation->accepted_at = null;
            $invitation->accepted_by = null;
            $invitation->revoked_at = null;
            $invitation->save();
            Notification::route('mail', $email)->notify(new GroupSignupInvitation($invitation, $token));
        }, 5);
    }

    public function resend(GroupJoinInvitation $invitation, User $actor): void
    {
        Gate::forUser($actor)->authorize('update', $invitation->group);
        $key = 'group-invitations:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw ValidationException::withMessages(['inviteEmail' => __('Please wait a minute before sending more invitations.')]);
        }
        RateLimiter::hit($key, 60);
        $this->send($invitation->group, $actor, $invitation->email, true);
    }
}
