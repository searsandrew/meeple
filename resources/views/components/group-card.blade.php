@props(['group'])

<flux:card {{ $attributes->class('group relative min-w-0 rounded-2xl! transition hover:border-teal-500! hover:shadow-md focus-within:ring-2 focus-within:ring-teal-600 focus-within:ring-offset-2 dark:focus-within:ring-teal-300') }}>
    <flux:card.bleed class="overflow-hidden">
        <x-group-cover :group="$group">
            @if ($group->owner_id === auth()->id())<flux:badge size="sm" color="teal" class="absolute right-3 top-3 bg-white! text-teal-950! shadow-sm">{{ __('Owner') }}</flux:badge>@endif
        </x-group-cover>
    </flux:card.bleed>
    <div class="mt-4 space-y-3">
        <div class="flex items-start justify-between gap-3">
            <flux:heading size="lg" level="3" class="min-w-0 break-words"><a href="{{ route('groups.show', $group) }}" wire:navigate class="text-zinc-900 after:absolute after:inset-0 after:z-10 after:rounded-2xl focus:outline-hidden dark:text-white">{{ $group->name }}</a></flux:heading>
            <span class="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-teal-50 px-2.5 py-1 text-xs font-semibold text-teal-900 dark:bg-teal-950 dark:text-teal-100" aria-label="{{ trans_choice(':count member|:count members', $group->member_count + 1) }}"><flux:icon.user-group class="size-4" />{{ $group->member_count + 1 }}</span>
        </div>
        <div class="flex min-w-0 items-center gap-2"><x-player-avatar :user="$group->owner" size="xs" class="shrink-0" /><p class="min-w-0 break-words text-sm text-zinc-600 dark:text-zinc-300">{{ __('Hosted by :name', ['name' => $group->owner->name]) }}</p></div>
        @if ($group->description)<flux:text size="sm" class="line-clamp-2 break-words">{{ $group->description }}</flux:text>@endif
    </div>
</flux:card>
