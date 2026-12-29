@php($locale = app()->getLocale())
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ \App\Http\Middleware\SetLocale::dir($locale) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        @include('partials.favicon')
        <title inertia>{{ isset($shareMeta) ? $shareMeta['title'] : config('app.name', 'ContactFoot') }}</title>
        @isset($shareMeta)
            {{-- Shareable player card (PlayerCardController::meta): link previews, never listed by search engines. --}}
            <meta name="robots" content="noindex, nofollow">
            <meta name="description" content="{{ $shareMeta['description'] }}">
            <meta property="og:type" content="profile">
            <meta property="og:site_name" content="Contactfoot">
            <meta property="og:title" content="{{ $shareMeta['title'] }}">
            <meta property="og:description" content="{{ $shareMeta['description'] }}">
            <meta property="og:image" content="{{ $shareMeta['image'] }}">
            <meta property="og:url" content="{{ $shareMeta['url'] }}">
            <meta property="og:locale" content="{{ $shareMeta['locale'] }}">
            <meta name="twitter:card" content="summary">
        @endisset

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@600;800&family=Barlow:wght@400;500;600&family=Noto+Sans:wght@400;600;800&family=Noto+Sans+Arabic:wght@400;600;800&family=Noto+Sans+SC:wght@400;600;800&display=swap" rel="stylesheet">

        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
