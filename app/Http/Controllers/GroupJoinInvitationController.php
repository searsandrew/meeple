<?php

namespace App\Http\Controllers;

use App\Actions\AcceptGroupSignupInvitation;
use App\Models\GroupJoinInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;

class GroupJoinInvitationController extends Controller
{
    public function show(string $token): Response
    {
        return response()->view('pages::group-invitations.show', [
            'invitation' => GroupJoinInvitation::forToken($token), 'token' => $token,
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function start(Request $request, string $token, AcceptGroupSignupInvitation $accept): RedirectResponse
    {
        $invitation = GroupJoinInvitation::forToken($token);
        if ($invitation === null || ! $invitation->available()) {
            return redirect()->route('group-invitations.show', $token)->withErrors(['invitation' => __('This invitation is no longer available. Ask the host for a new invitation.')]);
        }
        if ($request->user() !== null) {
            return $this->join($request, $token, $accept);
        }
        $existingAccount = User::query()->whereRaw('LOWER(email) = ?', [$invitation->email])->exists();
        if (! $existingAccount && ! Features::enabled(Features::registration())) {
            return back()->withErrors(['invitation' => __('New account registration is currently unavailable. Ask the host for help.')]);
        }
        $request->session()->put('group_join_invitation', $token);
        $request->session()->put('url.intended', route('group-invitations.continue', $token));

        return redirect()->route($existingAccount ? 'login' : 'register');
    }

    public function continue(Request $request, string $token, AcceptGroupSignupInvitation $accept): RedirectResponse
    {
        if (! hash_equals((string) $request->session()->get('group_join_invitation', ''), $token)) {
            return redirect()->route('group-invitations.show', $token);
        }

        return $this->join($request, $token, $accept);
    }

    private function join(Request $request, string $token, AcceptGroupSignupInvitation $accept): RedirectResponse
    {
        try {
            $group = $accept->accept($token, $request->user());
        } catch (ValidationException $exception) {
            return redirect()->route('group-invitations.show', $token)->withErrors($exception->errors());
        }
        $request->session()->forget('group_join_invitation');
        if ($request->user()->onboarding_step !== null) {
            $request->session()->put('onboarding_group', $group->public_code);
        }

        return redirect()->route('groups.show', $group)->with('group-joined', true);
    }
}
