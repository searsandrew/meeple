@props(['group'])

<div x-data="{ failed: false }" {{ $attributes->class('relative aspect-video w-full overflow-hidden bg-teal-900') }}>
    <div class="absolute inset-0 flex items-center justify-center bg-linear-to-br from-teal-900 via-teal-800 to-amber-700" aria-hidden="true">
        <span class="absolute -right-8 -top-14 size-48 rounded-full border-[24px] border-white/10"></span>
        <span class="absolute -bottom-20 -left-6 size-56 rounded-full border-[32px] border-white/10"></span>
        <flux:icon.user-group class="size-16 text-white/70" />
    </div>
    @if ($group->coverUrl())<img src="{{ $group->coverUrl() }}" alt="{{ __('Cover for :group', ['group' => $group->name]) }}" loading="lazy" x-show="!failed" x-on:error="failed = true" class="absolute inset-0 size-full object-cover" />@endif
    {{ $slot }}
</div>
