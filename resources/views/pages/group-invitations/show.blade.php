<x-layouts::auth :title="__('Group invitation')">
    <div class="space-y-6">
        @if ($invitation?->available())
            <p class="text-xs font-semibold uppercase tracking-widest text-teal-700 dark:text-teal-300">{{ __('Your seat at the table starts here') }}</p>
            <x-auth-header :title="__('Join :group', ['group' => $invitation->group->name])" :description="__(':owner invited you to their gaming group on Meeple.', ['owner' => $invitation->group->owner->name])" />
            <flux:text>{{ __('New to Meeple? Accept this invitation to create your account and automatically join this group. If you already have an account, you can sign in instead.') }}</flux:text>
            <div class="rounded-xl bg-teal-50 p-4 dark:bg-teal-950"><flux:text>{{ __('This invitation is for :email.', ['email' => $invitation->email]) }}</flux:text><flux:text size="sm" class="mt-2">{{ __('Expires :date.', ['date' => $invitation->expires_at->format('M j, Y')]) }}</flux:text></div>
            <flux:error name="invitation" />
            <flux:error name="email" />
            @if (auth()->check() && strtolower(auth()->user()->email) !== $invitation->email)
                <flux:callout variant="warning"><flux:callout.heading>{{ __('You’re signed in with a different email') }}</flux:callout.heading><flux:callout.text>{{ __('Sign out, then reopen this invitation and use the email it was sent to.') }}</flux:callout.text></flux:callout>
                <form method="POST" action="{{ route('logout') }}">@csrf<flux:button type="submit" class="w-full">{{ __('Sign out') }}</flux:button></form>
            @else
                <form method="POST" action="{{ route('group-invitations.start', $token) }}">@csrf<flux:button type="submit" variant="primary" class="min-h-12 w-full whitespace-normal!">{{ auth()->check() ? __('Accept and join group') : __('Accept invitation & continue') }}</flux:button></form>
            @endif
            <flux:text size="sm">{{ __('No friend request is needed. Joining a group does not reserve a game-night seat; you can RSVP after joining.') }}</flux:text>
        @else
            <x-auth-header :title="__('This invitation is no longer available')" :description="__('It may have expired, been revoked, or already been used. Ask the host to send you a new invitation.')" />
            <flux:button :href="auth()->check() ? route('groups.index') : route('login')" class="w-full">{{ auth()->check() ? __('Open my groups') : __('Sign in') }}</flux:button>
        @endif
    </div>
</x-layouts::auth>
