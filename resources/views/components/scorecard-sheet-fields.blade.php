@props(['definition', 'preview', 'model', 'keyPrefix', 'savingAction'])

<div {{ $attributes->class('@container overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900') }}>
    @php
        $offset = 0;
    @endphp
    @foreach (app(\App\Actions\ScorecardLayouts::class)->rules($definition) as $categoryIndex => $rule)
        @php
            $label = $definition['categories'][$categoryIndex];
            $points = $preview['scores'][$categoryIndex] ?? null;
            $multiple = count($rule['inputs']) > 1;
        @endphp
        <fieldset wire:key="sheet-category-{{ $keyPrefix }}-{{ $categoryIndex }}-{{ md5(json_encode([$label, $rule])) }}" class="min-w-0 space-y-2 border-t border-zinc-100 p-3 first:border-t-0 dark:border-zinc-800">
            <legend class="sr-only">{{ $label }}</legend>
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0"><p class="break-words text-sm font-semibold">{{ $label }}</p><p class="mt-0.5 break-words text-xs text-zinc-500 dark:text-zinc-400">@if ($rule['type'] === 'points'){{ __('Direct points · negatives allowed') }}@elseif ($rule['type'] === 'count'){{ trans_choice(':factor pts per item|:factor pts per :count items', $rule['divisor'], ['factor' => $rule['factor'], 'count' => $rule['divisor']]) }}@elseif ($rule['type'] === 'threshold'){{ __('Count → points') }}@else{{ __(':factor pts per set', ['factor' => $rule['factor']]) }}@if ($rule['squares']) · {{ __('+ squared counts') }}@endif @endif</p></div>
                <div class="shrink-0 text-right"><p @class(['text-base font-semibold tabular-nums', 'text-rose-700 dark:text-rose-300' => $points !== null && str_starts_with($points, '-'), 'text-teal-800 dark:text-teal-200' => $points !== null && ! str_starts_with($points, '-'), 'text-zinc-400 dark:text-zinc-500' => $points === null])>{{ $points ?? '—' }}<span class="ml-1 text-xs font-normal">{{ __('pts') }}</span></p><span class="sr-only">{{ $points === null ? __(':category is incomplete', ['category' => $label]) : __('Category preview: :score', ['score' => $points]) }}</span></div>
            </div>
            <div @class(['grid min-w-0 gap-2', 'grid-cols-2 @[18rem]:grid-cols-3' => $multiple, 'grid-cols-1' => ! $multiple])>
                @foreach ($rule['inputs'] as $inputIndex => $inputLabel)
                    @php
                        $index = $offset + $inputIndex;
                    @endphp
                    <div wire:key="sheet-input-{{ $keyPrefix }}-{{ $index }}-{{ md5($inputLabel) }}" @class(['min-w-0', 'grid grid-cols-[minmax(0,1fr)_6.5rem] items-center gap-2' => ! $multiple])>
                        @if (! $multiple)<p class="min-w-0 break-words text-xs text-zinc-600 dark:text-zinc-300">{{ $inputLabel !== $label ? $inputLabel : ($rule['type'] === 'points' ? __('Enter points') : __('Enter count')) }}</p>@endif
                        <flux:input wire:model.live.debounce.400ms="{{ $model }}.{{ $index }}" type="number" :step="$rule['type'] === 'points' ? '0.01' : '1'" :min="$rule['type'] === 'points' ? '-1000000' : '0'" max="1000000" :inputmode="$rule['type'] === 'points' ? 'text' : 'numeric'" :label="$multiple ? $inputLabel : null" :aria-label="$inputLabel" class="min-w-0 [&_input]:min-h-11 [&_input]:text-base! [&_input]:tabular-nums" wire:loading.attr="disabled" wire:target="{{ $savingAction }}" />
                    </div>
                @endforeach
            </div>
            @if ($rule['type'] === 'threshold')
                <details><summary class="flex min-h-11 cursor-pointer items-center text-xs font-medium text-accent-content">{{ __('View thresholds') }}</summary><div class="flex flex-wrap gap-1 pb-1">@foreach ($rule['thresholds'] as $thresholdIndex => $threshold)<flux:badge size="sm" wire:key="sheet-threshold-{{ $keyPrefix }}-{{ $categoryIndex }}-{{ $thresholdIndex }}">{{ $threshold['minimum'] }}+ → {{ $threshold['points'] }}</flux:badge>@endforeach</div></details>
            @endif
            @php
                $offset += count($rule['inputs']);
            @endphp
        </fieldset>
    @endforeach
</div>
