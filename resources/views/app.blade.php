<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <meta name="theme-color" content="#059669">
    <meta name="application-name" content="Vidriería Maradiaga ERP">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="apple-touch-icon" href="/icons/vidrieria-maradiaga-192.png">

    @if (config('privacy.encrypt_responses'))
        @php($vite = clone app(\Illuminate\Foundation\Vite::class))
        {{ $vite->createAssetPathsUsing(fn ($path) => '/'.ltrim($path, '/'))('resources/js/app.ts') }}
    @else
        @vite(['resources/js/app.ts'])
        @inertiaHead
    @endif
</head>

<body>
    @if (config('privacy.encrypt_responses'))
        <div id="app" data-encrypted-page="{{ json_encode(\App\Http\Middleware\EncryptPrivateResponse::sealInitialPage(request(), $page), JSON_THROW_ON_ERROR) }}"></div>
    @else
        @inertia
    @endif
</body>
</html>
