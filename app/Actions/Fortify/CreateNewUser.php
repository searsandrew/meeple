<?php

namespace App\Actions\Fortify;

use App\Actions\AcceptGroupSignupInvitation;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $user = new User([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);
            $user->onboarding_step = 0;
            $user->save();
            $token = session('group_join_invitation');
            if (is_string($token) && $token !== '') {
                $group = app(AcceptGroupSignupInvitation::class)->accept($token, $user);
                $user->refresh();
                $user->onboarding_track = 'player';
                $user->onboarding_step = 1;
                $user->save();
                session()->forget('group_join_invitation');
                session()->put('url.intended', route('groups.show', $group));
                session()->put('onboarding_group', $group->public_code);
                session()->flash('group-joined', true);
            }

            return $user;
        });
    }
}
