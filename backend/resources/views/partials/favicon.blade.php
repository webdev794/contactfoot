{{--
    The prototype's tab icon (decisions.md 2026-12-29): favicon.ico holds it at 16, 32, 48 and 64 px, apple-touch-icon.png
    at 180 px (iPhone home screen). asset() gives the full address with the /ContactFoot subfolder (ASSET_URL / APP_URL), so
    the browser never asks the host's own /favicon.ico.
--}}
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
