<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

@php($applicationName = config('app.name') === 'Laravel' ? 'Meeple' : config('app.name', 'Meeple'))
<title>{{ filled($title ?? null) ? $title.' · '.$applicationName : $applicationName }}</title>

<link rel="icon" href="/favicon.ico?v=meeple" sizes="32x32">
<link rel="icon" href="/favicon.svg?v=meeple" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=meeple" sizes="180x180">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
