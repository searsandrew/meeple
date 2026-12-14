@php
    $settingsPages = [
        ['label' => __('Profile'), 'route' => 'profile.edit'],
        ['label' => __('Security'), 'route' => 'security.edit'],
        ['label' => __('Notifications'), 'route' => 'notifications.edit'],
        ['label' => __('Appearance'), 'route' => 'appearance.edit'],
    ];
@endphp

<div class="flex min-w-0 flex-col gap-6 md:flex-row md:items-start md:gap-10">
    <div class="w-full min-w-0 md:w-[220px] md:shrink-0">
        <nav class="md:hidden" aria-label="{{ __('Settings sections') }}">
            <flux:dropdown position="bottom" align="start" class="block w-full">
                <flux:button icon-trailing="chevron-down" class="min-h-11 w-full justify-between!" :aria-label="__('Settings section: :section', ['section' => $heading])">{{ $heading }}</flux:button>
                <flux:menu class="w-64 max-w-[calc(100vw-2rem)]">
                    @foreach ($settingsPages as $page)
                        <flux:menu.item :href="route($page['route'])" wire:navigate :aria-current="$page['label'] === $heading ? 'page' : null" :class="$page['label'] === $heading ? 'bg-teal-50! text-teal-900! dark:bg-teal-950! dark:text-teal-100!' : ''">{{ $page['label'] }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
        </nav>
        <nav class="hidden md:block" aria-label="{{ __('Settings') }}">
            <flux:navlist>
                @foreach ($settingsPages as $page)
                    <flux:navlist.item :href="route($page['route'])" :current="$page['label'] === $heading" :aria-current="$page['label'] === $heading ? 'page' : null" wire:navigate>{{ $page['label'] }}</flux:navlist.item>
                @endforeach
            </flux:navlist>
        </nav>
    </div>

    <div class="min-w-0 flex-1 self-stretch">
        <flux:heading level="2">{{ $heading ?? '' }}</flux:heading>
        <flux:subheading>{{ $subheading ?? '' }}</flux:subheading>

        <div class="mt-5 w-full max-w-lg">
            {{ $slot }}
        </div>
    </div>
</div>
