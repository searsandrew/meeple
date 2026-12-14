<?php

namespace App\Actions;

use App\Models\Group;
use App\Models\GroupJoinInvitation;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcceptGroupSignupInvitation
{
    public function accept(string $token, User $user): Group
    {
        $found = GroupJoinInvitation::forToken($token);
        if ($found === null) {
            throw ValidationException::withMessages(['invitation' => __('This invitation is invalid. Ask the host to send a new one.')]);
        }

        return DB::transaction(function () use ($found, $token, $user): Group {
            $group = Group::query()->lockForUpdate()->findOrFail($found->group_id);
            $invitation = GroupJoinInvitation::query()->lockForUpdate()->findOrFail($found->id);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! hash_equals($invitation->token_hash, hash('sha256', $token)) || ! $invitation->available()) {
                throw ValidationException::withMessages(['invitation' => __('This invitation has expired, was revoked, or has already been used. Ask the host for a new invitation.')]);
            }
            if (Str::lower($user->email) !== $invitation->email) {
                throw ValidationException::withMessages(['email' => __('Use the email address this invitation was sent to.')]);
            }
            if ($group->owner_id !== $user->id) {
                $membership = $group->memberships()->firstOrNew(['user_id' => $user->id]);
                $membership->accepted_at ??= now();
                $membership->save();
            }
            $invitation->accepted_at = now();
            $invitation->acceptedBy()->associate($user);
            $invitation->save();
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                DB::afterCommit(fn () => event(new Verified($user)));
            }

            return $group;
        }, 5);
    }
}
