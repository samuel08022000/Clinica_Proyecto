<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#1b2638">
    <meta name="description" content="@yield('meta_description', config('clinic.identity.description'))">
    <title>@yield('title', config('clinic.identity.name'))</title>
    <link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/sedemed-escudo.png') }}">
    @fonts
    <script>
        (function () {
            document.documentElement.classList.add('js');
            try {
                var saved = localStorage.getItem('clinic-theme');
                var theme = saved === 'dark' || saved === 'light'
                    ? saved
                    : (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                document.documentElement.dataset.theme = theme;
            } catch (e) {
                document.documentElement.dataset.theme = 'light';
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body class="@yield('body_class')">
    <a class="skip-link" href="#contenido-principal">Saltar al contenido</a>
    @yield('content')
    @stack('scripts')
</body>
</html>
