@props(['game', 'compact' => false])

<div {{ $attributes->class(['relative flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-canvas dark:bg-zinc-800', 'aspect-square' => $compact, 'aspect-[4/3]' => !$compact]) }}>
    @if ($game->thumbnail_url)
        <img src="{{ $game->thumbnail_url }}" alt="{{ __('Cover of :game', ['game' => $game->name]) }}" loading="lazy" referrerpolicy="no-referrer" class="absolute inset-0 h-full w-full object-contain p-3" />
    @else
        <div class="flex flex-col items-center gap-2 p-3 text-teal-700 dark:text-teal-300">
            <flux:icon.squares-2x2 class="size-7" aria-hidden="true" />
            @unless ($compact)<span class="text-xs">{{ __('No cover available') }}</span>@endunless
        </div>
    @endif
</div>
