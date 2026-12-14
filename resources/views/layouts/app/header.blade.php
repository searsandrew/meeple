<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="meeple-shell min-h-screen bg-canvas text-zinc-800 dark:bg-zinc-950 dark:text-zinc-100">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:p-3 focus:text-teal-900">{{ __('Skip to content') }}</a>
        @php
            $navigation = [
                ['label' => __('Home'), 'mobile' => __('Home'), 'route' => 'dashboard', 'icon' => 'home', 'current' => request()->routeIs('dashboard')],
                ['label' => __('Game nights'), 'mobile' => __('Nights'), 'route' => 'game-nights.index', 'icon' => 'calendar-days', 'current' => request()->routeIs('game-nights.*', 'scorecards.show')],
                ['label' => __('Groups'), 'mobile' => __('Groups'), 'route' => 'groups.index', 'icon' => 'user-group', 'current' => request()->routeIs('groups.*')],
                ['label' => __('Friends'), 'mobile' => __('Friends'), 'route' => 'friends.index', 'icon' => 'users', 'current' => request()->routeIs('friends.*')],
            ];
        @endphp
        <flux:header class="sticky top-0 z-40 border-b border-teal-900/10 bg-canvas/95 px-4! backdrop-blur sm:px-6! dark:border-white/10 dark:bg-zinc-950/95">
            <div class="mx-auto flex w-full max-w-7xl items-center gap-3 lg:gap-8">
                <flux:brand name="Meeple" :href="route('dashboard')" wire:navigate class="min-h-11 shrink-0">
                    <x-slot name="logo" class="relative size-9 min-w-9 overflow-visible! rounded-xl bg-teal-800 text-white shadow-sm dark:bg-teal-400 dark:text-teal-950">
                        <x-app-logo-icon class="size-5 shrink-0" />
                        <span class="absolute -right-0.5 -top-0.5 size-2.5 rounded-full border-2 border-canvas bg-coral dark:border-zinc-950" aria-hidden="true"></span>
                    </x-slot>
                </flux:brand>
                <nav class="hidden lg:block" aria-label="{{ __('Main navigation') }}">
                    <flux:navbar>
                        @foreach ($navigation as $item)<flux:navbar.item :href="route($item['route'])" :current="$item['current']" :aria-current="$item['current'] ? 'page' : null" wire:navigate>{{ $item['label'] }}</flux:navbar.item>@endforeach
                    </flux:navbar>
                </nav>
                <div class="ml-auto flex items-center gap-2">
                    <flux:dropdown position="bottom" align="end">
                        <flux:button variant="ghost" icon-trailing="chevron-down" :class="'min-h-11 '.(request()->routeIs('collection.*', 'plays.*', 'scorecard-designs.*') ? 'text-accent-content!' : '')" :aria-label="__('More navigation')">{{ __('More') }}</flux:button>
                        <flux:menu>
                            <flux:menu.item :href="route('collection.index')" :aria-current="request()->routeIs('collection.*') ? 'page' : null" wire:navigate>{{ __('My collection') }}</flux:menu.item>
                            <flux:menu.item :href="route('plays.index')" :aria-current="request()->routeIs('plays.*') ? 'page' : null" wire:navigate>{{ __('My plays') }}</flux:menu.item>
                            <flux:menu.item :href="route('scorecard-designs.index')" :aria-current="request()->routeIs('scorecard-designs.*') ? 'page' : null" wire:navigate>{{ __('Scorecard designs') }}</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                    <x-desktop-user-menu />
                </div>
            </div>
        </flux:header>
        {{ $slot }}
        <nav class="fixed inset-x-0 bottom-0 z-40 grid grid-cols-4 gap-1 border-t border-teal-900/10 bg-white/95 px-2 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] shadow-[0_-4px_24px_0_rgb(0_0_0/0.04)] backdrop-blur lg:hidden dark:border-white/10 dark:bg-zinc-900/95" aria-label="{{ __('Mobile navigation') }}">
            @foreach ($navigation as $item)
                <flux:button :href="route($item['route'])" wire:navigate variant="ghost" :aria-current="$item['current'] ? 'page' : null" :class="'h-auto! min-h-14! rounded-xl! px-1! py-2! '.($item['current'] ? 'bg-teal-50! text-teal-800! dark:bg-teal-950! dark:text-teal-200!' : 'text-zinc-500! dark:text-zinc-400!')"><span class="flex flex-col items-center gap-1"><flux:icon :name="$item['icon']" class="size-5" /><span class="text-xs font-medium">{{ $item['mobile'] }}</span></span></flux:button>
            @endforeach
        </nav>
        <footer class="mx-auto max-w-7xl px-4 pb-24 text-xs text-zinc-500 sm:px-6 lg:pb-6 dark:text-zinc-400"><a href="https://unavatar.io" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ __('Avatars provided by Unavatar') }}</a></footer>
        @persist('toast')<flux:toast.group><flux:toast class="mb-24 lg:mb-0" /></flux:toast.group>@endpersist
        <livewire:guided-walkthrough />
        @fluxScripts
    </body>
</html>
