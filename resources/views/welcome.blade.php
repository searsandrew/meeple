<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('partials.head', ['title' => __('More game nights. Less planning.')])
    <meta name="description" content="{{ __('Bring your gaming group together with Meeple. Plan recurring game nights, reserve seats, coordinate snacks, and keep the scores worth remembering.') }}" />
    <meta property="og:title" content="{{ __('Meeple — More game nights. Less planning.') }}" />
    <meta property="og:description" content="{{ __('Your people, your games, and a seat at the table. Plan your next game night with Meeple.') }}" />
    <meta property="og:image" content="{{ asset('images/welcome/dashboard.jpg') }}" />
</head>
<body class="meeple-shell bg-canvas text-zinc-800 antialiased dark:bg-zinc-950 dark:text-zinc-100">
    @php
        $canRegister = Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::registration());
        $startUrl = auth()->check() ? route('dashboard') : ($canRegister ? route('register') : route('login'));
        $startLabel = auth()->check() ? __('Open your dashboard') : ($canRegister ? __('Bring your table together') : __('Log in to Meeple'));
        $features = [
            ['icon' => 'calendar-days', 'title' => __('Make it a regular thing'), 'text' => __('One night or every third Saturday. Plan a series, then edit or cancel the dates that don’t work.')],
            ['icon' => 'user-group', 'title' => __('Your people, your groups'), 'text' => __('Find friends and gather them into groups. Open nights to your group so new members can join in too.')],
            ['icon' => 'clock', 'title' => __('A seat, without the guesswork'), 'text' => __('See who’s coming, reserve a spot, or join the waitlist. Seat offers and reminders arrive by email.')],
            ['icon' => 'chat-bubble-left-right', 'title' => __('Sort out the little things'), 'text' => __('Keep the conversation, food plans, and snack contributions right on the game night.')],
            ['icon' => 'squares-2x2', 'title' => __('Put your shelf to work'), 'text' => __('Add games to your collection or import from BoardGameGeek, then choose what’s coming to the table.')],
            ['icon' => 'trophy', 'title' => __('Keep the friendly rivalry'), 'text' => __('Log plays, scores, and winners. Use community scorecards or build your own, and follow your group’s stats.')],
        ];
    @endphp
    <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-white focus:p-3 focus:text-teal-900">{{ __('Skip to content') }}</a>
    <header class="border-b border-teal-900/10 dark:border-white/10">
        <nav aria-label="{{ __('Main navigation') }}" class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-5 sm:px-6 lg:px-8">
            <flux:brand name="Meeple" :href="route('home')" class="shrink-0">
                <x-slot name="logo" class="relative size-10 min-w-10 overflow-visible! rounded-xl bg-teal-800 text-white dark:bg-teal-400 dark:text-teal-950"><x-app-logo-icon class="size-6 shrink-0" /><span class="absolute -right-0.5 -top-0.5 size-2.5 rounded-full border-2 border-canvas bg-coral dark:border-zinc-950" aria-hidden="true"></span></x-slot>
            </flux:brand>
            <div class="flex items-center gap-2 sm:gap-5">
                <a href="#features" class="hidden text-sm font-medium hover:text-teal-700 sm:block dark:hover:text-teal-300">{{ __('What’s inside') }}</a>
                @auth
                    <flux:button :href="route('dashboard')" variant="primary">{{ __('Dashboard') }}</flux:button>
                @else
                    <flux:button :href="route('login')" variant="ghost">{{ __('Log in') }}</flux:button>
                    @if ($canRegister)<flux:button :href="route('register')" variant="primary">{{ __('Sign up') }}</flux:button>@endif
                @endauth
            </div>
        </nav>
    </header>
    <main id="main-content" tabindex="-1">
        <section class="relative overflow-hidden px-4 pt-14 pb-16 sm:px-6 sm:pt-20 lg:px-8 lg:pt-24">
            <div class="pointer-events-none absolute -right-28 top-20 size-96 rounded-full bg-amber-200/40 blur-3xl dark:bg-amber-800/15" aria-hidden="true"></div>
            <div class="relative mx-auto max-w-7xl">
                <div class="grid items-end gap-8 lg:grid-cols-[1.3fr_1fr] lg:gap-16">
                    <div>
                        <p class="mb-5 flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.2em] text-teal-800 dark:text-teal-300"><span class="size-2 rounded-full bg-coral" aria-hidden="true"></span>{{ __('Good company. Great games.') }}</p>
                        <h1 class="max-w-3xl text-5xl leading-[1.05] font-semibold tracking-[-0.05em] sm:text-6xl lg:text-7xl">{{ __('More game nights.') }}<br /><span class="text-teal-800 dark:text-teal-300">{{ __('Less planning.') }}</span></h1>
                    </div>
                    <div class="max-w-md space-y-6 lg:pb-2">
                        <p class="text-lg leading-relaxed text-zinc-600 dark:text-zinc-300">{{ __('The best part of game night is being together. Meeple gets your group from “we should play sometime” to a full table—with the plans, players, and games in one place.') }}</p>
                        <div class="flex flex-wrap items-center gap-3"><flux:button :href="$startUrl" variant="primary" icon-trailing="arrow-right" class="min-h-12">{{ $startLabel }}</flux:button><a href="#in-action" class="px-1 py-3 text-sm font-medium underline decoration-teal-700/30 underline-offset-4 hover:text-teal-700 dark:hover:text-teal-300">{{ __('Take a look inside') }}</a></div>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('For your weekly crew, monthly meetup, and “one more round” friends.') }}</p>
                    </div>
                </div>
                <figure id="in-action" class="relative mt-12 scroll-mt-6 sm:mt-16">
                    <div class="rounded-3xl bg-teal-900 p-3 shadow-xl shadow-teal-950/10 sm:p-6 lg:pr-32 dark:bg-teal-950">
                        <div class="mb-3 flex items-center gap-2 px-1 text-xs text-teal-100"><span class="flex gap-1.5" aria-hidden="true"><span class="size-2 rounded-full bg-coral"></span><span class="size-2 rounded-full bg-amber-300"></span><span class="size-2 rounded-full bg-teal-400"></span></span><span class="ml-2">{{ __('Your next great night starts here') }}</span></div>
                        <a href="{{ asset('images/welcome/dashboard.jpg') }}" target="_blank" rel="noopener" aria-label="{{ __('View full dashboard screenshot (opens in a new tab)') }}"><img src="{{ asset('images/welcome/dashboard.jpg') }}" width="1280" height="900" alt="{{ __('Meeple dashboard showing an upcoming game night, available seats, and group plans with sample players.') }}" fetchpriority="high" class="w-full rounded-xl border border-white/10" /></a>
                    </div>
                    <div class="absolute -right-2 -bottom-5 hidden w-[20%] max-w-56 rotate-3 overflow-hidden rounded-[1.8rem] border-[6px] border-zinc-800 bg-canvas shadow-2xl sm:block lg:right-5"><img src="{{ asset('images/welcome/mobile-agenda.jpg') }}" width="390" height="844" alt="{{ __('Mobile agenda showing upcoming nights and bottom navigation.') }}" class="w-full" loading="lazy" /></div>
                    <figcaption class="mt-4 text-sm text-zinc-500 dark:text-zinc-400">{{ __('A real look at Meeple, with a sample gaming group. Ready for your laptop or your phone.') }}</figcaption>
                </figure>
            </div>
        </section>
        <section id="features" aria-labelledby="features-heading" class="scroll-mt-6 border-y border-teal-900/10 bg-white px-4 py-16 sm:px-6 sm:py-20 lg:px-8 dark:border-white/10 dark:bg-zinc-900">
            <div class="mx-auto max-w-7xl">
                <div class="max-w-2xl"><p class="text-xs font-semibold uppercase tracking-[0.2em] text-teal-700 dark:text-teal-300">{{ __('From the first invite to the final score') }}</p><h2 id="features-heading" class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">{{ __('Everything around the table.') }}</h2><p class="mt-4 text-lg text-zinc-500 dark:text-zinc-400">{{ __('A little less organizing. A lot more playing.') }}</p></div>
                <div class="mt-10 grid gap-x-10 gap-y-10 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($features as $feature)
                        <article class="space-y-3"><span @class(['inline-flex size-11 items-center justify-center rounded-2xl', 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200' => $loop->index % 3 === 0, 'bg-teal-50 text-teal-800 dark:bg-teal-950 dark:text-teal-200' => $loop->index % 3 === 1, 'bg-orange-50 text-orange-800 dark:bg-orange-950 dark:text-orange-200' => $loop->index % 3 === 2])><flux:icon :name="$feature['icon']" class="size-5" /></span><h3 class="text-lg font-semibold tracking-tight">{{ $feature['title'] }}</h3><p class="max-w-sm leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $feature['text'] }}</p></article>
                    @endforeach
                </div>
            </div>
        </section>
        <section aria-labelledby="night-heading" class="mx-auto grid max-w-7xl items-center gap-10 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-[0.8fr_1.2fr] lg:gap-16 lg:px-8">
            <div><p class="text-xs font-semibold uppercase tracking-[0.2em] text-teal-700 dark:text-teal-300">{{ __('One night. One place for the details.') }}</p><h2 id="night-heading" class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">{{ __('“Who’s coming?” has an answer.') }}</h2><p class="mt-5 leading-relaxed text-zinc-600 dark:text-zinc-400">{{ __('Give every game night a home. Players can check the time and place, save it to their calendar, see who’s coming, and help with the snacks. Hosts get their own controls to keep things running smoothly.') }}</p><ul class="mt-6 space-y-3 text-sm font-medium">@foreach ([__('First-come seats and an orderly waitlist'), __('Group-open nights or individual invitations'), __('Plans that stay private to your group')] as $benefit)<li class="flex items-center gap-3"><flux:icon.check class="size-5 shrink-0 text-teal-700 dark:text-teal-300" />{{ $benefit }}</li>@endforeach</ul></div>
            <figure class="min-w-0"><a href="{{ asset('images/welcome/game-night.jpg') }}" target="_blank" rel="noopener" aria-label="{{ __('View full game-night screenshot (opens in a new tab)') }}" class="block overflow-hidden rounded-2xl border border-teal-900/10 bg-white p-2 shadow-lg dark:border-white/10 dark:bg-zinc-900"><img src="{{ asset('images/welcome/game-night.jpg') }}" width="1280" height="900" loading="lazy" alt="{{ __('A sample game night with time, location, games, attendees, discussion tabs, and separate host controls.') }}" class="w-full rounded-xl" /></a><figcaption class="mt-3 text-sm text-zinc-500 dark:text-zinc-400">{{ __('The plan, the people, and the table—all together.') }}</figcaption></figure>
        </section>
        <section class="px-4 pb-16 sm:px-6 lg:px-8" aria-labelledby="start-heading">
            <div class="relative mx-auto max-w-7xl overflow-hidden rounded-3xl bg-teal-900 p-7 text-white sm:p-12">
                <div class="pointer-events-none absolute -right-10 -top-20 size-80 rounded-full border-[40px] border-teal-800/70" aria-hidden="true"></div>
                <div class="relative grid items-center gap-8 lg:grid-cols-[1fr_auto]"><div class="max-w-xl"><p class="text-xs font-semibold uppercase tracking-[0.2em] text-amber-200">{{ __('The next move is yours') }}</p><h2 id="start-heading" class="mt-3 text-3xl font-semibold tracking-tight sm:text-4xl">{{ __('Make room for game night.') }}</h2><p class="mt-4 leading-relaxed text-teal-100">{{ __('Create your account, gather your people, and put something worth looking forward to on the calendar. We’ll show you around when you arrive.') }}</p></div><div class="space-y-3"><flux:button :href="$startUrl" icon-trailing="arrow-right" class="min-h-12 border-0! bg-amber-300! text-teal-950! hover:bg-amber-200!">{{ $startLabel }}</flux:button><p class="text-sm text-teal-100">{{ $canRegister && ! auth()->check() ? __('Joining friends? Follow your group invitation to sign up and join in one go.') : __('Your people. Your games. Your next great night.') }}</p></div></div>
            </div>
        </section>
    </main>
    <footer class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 border-t border-teal-900/10 px-4 py-6 text-sm text-zinc-500 sm:px-6 lg:px-8 dark:border-white/10 dark:text-zinc-400"><p>{{ __('Meeple · Good company. Great games.') }}</p><p>{{ __('Made for the people around your table.') }} <a href="https://unavatar.io" class="underline underline-offset-4" target="_blank" rel="noopener">{{ __('Avatars provided by Unavatar') }}</a></p></footer>
    @fluxScripts
</body>
</html>
