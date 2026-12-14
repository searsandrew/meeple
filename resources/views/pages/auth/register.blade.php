<x-layouts::auth :title="__('Register')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Create an account')" :description="__('Enter your details below to create your account')" />

        @php($unavailableInvitation = session('group_join_invitation') && ! ($groupInvitation ?? null)?->available())
        @if ($unavailableInvitation)
            <flux:callout variant="warning"><flux:callout.heading>{{ __('This invitation is no longer available') }}</flux:callout.heading><flux:callout.text>{{ __('Ask the host to resend it, then use the new link to create your account and join the group.') }}</flux:callout.text></flux:callout>
        @elseif ($groupInvitation ?? null)
            <flux:callout color="teal"><flux:callout.heading>{{ __('Join :group', ['group' => $groupInvitation->group->name]) }}</flux:callout.heading><flux:callout.text>{{ __('Create your Meeple account below. You’ll automatically join this group—there’s no second invitation to accept.') }}</flux:callout.text></flux:callout>
        @endif
        <flux:error name="invitation" />

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />

        @unless ($unavailableInvitation)
        <form method="POST" action="{{ route('register.store') }}" class="flex flex-col gap-6">
            @csrf
            <!-- Name -->
            <flux:input
                name="name"
                :label="__('Name')"
                :value="old('name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                :placeholder="__('Full name')"
            />

            <!-- Email Address -->
            <flux:input
                name="email"
                :label="__('Email address')"
                :value="($groupInvitation ?? null)?->email ?? old('email')"
                :readonly="($groupInvitation ?? null) !== null"
                type="email"
                required
                autocomplete="email"
                placeholder="email@example.com"
            />

            <!-- Password -->
            <flux:input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <!-- Confirm Password -->
            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Confirm password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <div class="flex items-center justify-end">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    {{ __('Create account') }}
                </flux:button>
            </div>
        </form>
        @endunless

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>{{ __('Already have an account?') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('Log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
