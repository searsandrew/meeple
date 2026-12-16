@props(['type'])

@php
    $examples = [
        'points' => __('Example: 8 points plus a 2-point penalty gives 6 points.'),
        'count' => __('Example: 8 items make 2 complete groups of 3, with 2 items left over.'),
        'threshold' => __('Example: counts of zero score minus 1, at least 2 score 1, and 5 or more score 4.'),
        'sets' => __('Example: one A, one B, and one C make one complete set.'),
    ];
@endphp

<div role="img" aria-label="{{ $examples[$type] }}" {{ $attributes->class('flex min-h-12 flex-wrap items-center gap-2 rounded-lg bg-teal-50 px-3 py-2 font-semibold tabular-nums text-teal-950 dark:bg-teal-950 dark:text-teal-100') }}>
    @if ($type === 'points')
        <span class="rounded border border-current/20 bg-white/60 px-2 py-1 dark:bg-white/10">8</span><span>+</span><span class="rounded border border-current/20 bg-white/60 px-2 py-1 dark:bg-white/10">−2</span><span>=</span><span>{{ __('6 points') }}</span>
    @elseif ($type === 'count')
        <span class="rounded border border-current/20 px-1.5 py-1 text-amber-700 dark:text-amber-300">●●●</span><span class="rounded border border-current/20 px-1.5 py-1 text-amber-700 dark:text-amber-300">●●●</span><span class="text-amber-700 dark:text-amber-300">●●</span><span>→ {{ __('2 groups') }}</span>
    @elseif ($type === 'threshold')
        <span class="rounded border border-current/20 px-2 py-1">0 → −1</span><span class="rounded border border-current/20 px-2 py-1">2 → 1</span><span class="rounded border border-current/20 px-2 py-1">5+ → 4</span>
    @else
        <span class="rounded-full border border-current/20 px-2 py-1">A</span><span class="rounded border border-current/20 px-2 py-1">B</span><span class="rounded border border-current/20 px-2 py-1">C</span><span>→ {{ __('1 set') }}</span>
    @endif
</div>
