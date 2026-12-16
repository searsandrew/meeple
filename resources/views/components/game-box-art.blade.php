@props(['name', 'src' => null])

<div x-data="{ failed: false }" {{ $attributes->class('relative flex aspect-square items-center justify-center overflow-hidden rounded-xl bg-teal-50 dark:bg-teal-950') }}>
    @if ($src)
        <img x-show="!failed" x-on:error="failed = true" src="{{ $src }}" alt="{{ __(':game box art', ['game' => $name]) }}" loading="lazy" class="absolute inset-0 size-full object-contain p-3" />
    @endif
    <div @if ($src) x-show="failed" x-cloak @endif class="flex size-full items-center justify-center p-4 text-center" role="img" aria-label="{{ __('No box art available for :game', ['game' => $name]) }}">
        <span class="text-3xl font-semibold text-teal-800 dark:text-teal-200" aria-hidden="true">{{ mb_strtoupper(mb_substr($name, 0, 1)) }}</span>
    </div>
</div>
