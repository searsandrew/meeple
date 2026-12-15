<flux:dropdown position="bottom" align="end">
    <flux:profile
        :initials="auth()->user()->initials()"
        :avatar="auth()->user()->avatarUrl()"
        :aria-label="__('Account menu')"
        class="min-h-11 min-w-11"
        data-test="account-menu-button"
    />

    <flux:menu class="max-w-80">
        <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
            <flux:avatar
                :name="auth()->user()->name"
                :src="auth()->user()->avatarUrl()"
                :initials="auth()->user()->initials()"
            />
            <div class="grid min-w-0 flex-1 text-start text-sm leading-tight">
                <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
            </div>
        </div>
        <flux:menu.separator />
        <flux:menu.radio.group>
            <flux:menu.item :href="route('profile.edit')" icon="cog" :aria-current="request()->routeIs('profile.edit') ? 'page' : null" wire:navigate>
                {{ __('Settings') }}
            </flux:menu.item>
            <flux:menu.item as="button" x-data x-on:click="$dispatch('start-walkthrough')" icon="question-mark-circle">
                {{ __('Getting started') }}
            </flux:menu.item>
            <flux:menu.item icon="bug-ant" :href="route('support.index')" wire:navigate>{{ __('Report a problem') }}</flux:menu.item>
            @can('administer-support')
                <flux:menu.item icon="lifebuoy" :href="route('admin.index')" wire:navigate>{{ __('Support admin') }}</flux:menu.item>
            @endcan
            <form method="POST" action="{{ route('logout') }}" class="w-full">
                @csrf
                <flux:menu.item
                    as="button"
                    type="submit"
                    icon="arrow-right-start-on-rectangle"
                    class="w-full cursor-pointer"
                    data-test="logout-button"
                >
                    {{ __('Log out') }}
                </flux:menu.item>
            </form>
        </flux:menu.radio.group>
    </flux:menu>
</flux:dropdown>
