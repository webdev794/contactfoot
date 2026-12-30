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

        {{-- Fonts are self-hosted in app.css (resources/css/fonts.css): no blocking stylesheet from another site (decisions.md 2026-12-30 "Offers board under 3 s on 3G"). --}}
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        {{-- The page language's texts (one chunk, see localeCatalogs() in vite.config.js) load next to app.js, not after it. --}}
        @php($localeCatalog = \App\Services\LocaleCatalog::url($locale))
        @if ($localeCatalog)
            <link rel="modulepreload" href="{{ $localeCatalog }}">
        @endif
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
