<x-layouts::app.header :title="$title ?? null">
    <main id="main-content" tabindex="-1" class="mx-auto w-full max-w-7xl px-4 pt-6 pb-[calc(6rem+env(safe-area-inset-bottom))] sm:px-6 sm:pt-8 lg:px-8 lg:pb-12">
        {{ $slot }}
    </main>
</x-layouts::app.header>
