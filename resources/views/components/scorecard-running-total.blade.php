@props(['preview', 'label'])

<div {{ $attributes->class('flex flex-wrap items-center justify-between gap-2 rounded-xl bg-teal-900 px-4 py-3 text-white dark:bg-teal-950') }} aria-live="polite" aria-atomic="true">
    <div><p class="text-xs font-medium text-teal-100">{{ $label }}</p><p class="mt-1 text-xs text-teal-200">{{ $preview ? __(':ready / :total categories complete', ['ready' => $preview['completed'], 'total' => $preview['count']]) : __('Finish your scoring rules to begin') }}</p></div>
    <p class="text-2xl font-semibold tabular-nums">{{ $preview['subtotal'] ?? '—' }}</p>
    @if ($preview && $preview['total'] === null)<p class="w-full text-xs text-teal-100">{{ $preview['completed'] < $preview['count'] ? __('Running subtotal · unfinished categories are not included.') : __('Check score values before saving a complete total.') }}</p>@endif
</div>
