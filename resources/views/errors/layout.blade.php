{{--
    Gabarit commun des pages d'erreur.

    Il doit pouvoir s'afficher même quand l'application est en panne : aucune
    requête à la base, aucune session, aucun utilisateur, aucun JavaScript. Si
    les fichiers compilés par Vite manquent, la page s'affiche sans thème
    plutôt que de provoquer une seconde erreur.
--}}
@php
    try {
        $soldierStyles = app(\Illuminate\Foundation\Vite::class)(['resources/css/app.css'])->toHtml();
    } catch (\Throwable) {
        $soldierStyles = '';
    }
@endphp
<!DOCTYPE html>
<html lang="fr" data-theme="{{ \App\Helpers\Theme::name() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="{{ \App\Helpers\Theme::background() }}">
    <title>@yield('title') · Soldier</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    {!! $soldierStyles !!}
</head>
<body>
<div class="s-error">
    <x-soldier.backdrop :video="false" :locks="6" />

    <header class="s-error-bar">
        <a href="{{ url('/') }}" class="navbar-logo">
            <span class="s-logo-ring"><img src="{{ asset('assets/Soldier-Logo.png') }}" alt="" class="logo-img" width="36" height="36"></span>
            <span>SOLDIER</span>
        </a>
    </header>

    <main class="s-error-main">
        <div class="s-error-inner">
            @yield('content')
        </div>
    </main>
</div>
</body>
</html>
