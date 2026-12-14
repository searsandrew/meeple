@props(['size' => 'lg', 'level' => 2])

<flux:heading :size="$size" :level="$level" x-data x-id="['modal-title']" x-init="
    $el.id = $id('modal-title');
    $el.closest('dialog')?.setAttribute('aria-labelledby', $el.id);
" {{ $attributes }}>{{ $slot }}</flux:heading>
