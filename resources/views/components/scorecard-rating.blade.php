@props(['rating' => null, 'count' => 0])

<span class="inline-flex flex-wrap items-center gap-2" role="img" aria-label="{{ $count ? __(':rating out of 5 from :count ratings', ['rating' => number_format((float) $rating, 1), 'count' => $count]) : __('Not rated yet') }}">
    <span class="inline-flex" aria-hidden="true">
        @for ($star = 0; $star < 5; $star++)
            <span class="relative block size-4"><flux:icon.star variant="outline" class="size-4 text-zinc-400" /><span class="absolute inset-y-0 left-0 overflow-hidden" style="width: {{ min(100, max(0, ((float) $rating - $star) * 100)) }}%"><flux:icon.star variant="solid" class="size-4 text-amber-600 dark:text-amber-400" /></span></span>
        @endfor
    </span>
    <span class="text-xs text-zinc-600 dark:text-zinc-300" aria-hidden="true">{{ $count ? number_format((float) $rating, 1).' / 5 ('.$count.')' : __('Not rated yet') }}</span>
</span>
