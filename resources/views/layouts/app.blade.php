<!DOCTYPE html>
<html lang="fr" class="@yield('html-class')">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="@yield('theme', '#003366')">
<meta name="robots" content="noindex">
<title>@hasSection('title')@yield('title') · @endif ZUKO Meet</title>
<link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
<link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
<link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="ZUKO Meet">
<link rel="stylesheet" href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/fontawesome.min.css') }}">
<link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/solid.min.css') }}">
<link rel="stylesheet" href="{{ asset('css/zukomeet.css') }}?v={{ @filemtime(public_path('css/zukomeet.css')) }}">
@stack('styles')
</head>
<body class="@yield('body-class')">
@yield('content')
<script src="{{ asset('vendor/bootstrap/bootstrap.bundle.min.js') }}"></script>
<script>
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => navigator.serviceWorker.register('{{ asset('sw.js') }}').catch(() => {}));
}
</script>
@stack('scripts')
</body>
</html>
