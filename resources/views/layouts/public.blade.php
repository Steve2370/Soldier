<!DOCTYPE html>
<html lang="fr" data-theme="{{ \App\Helpers\Theme::name() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @auth
        <meta name="soldier-user" content="{{ auth()->id() }}">
    @endauth
    <meta name="theme-color" content="{{ \App\Helpers\Theme::background() }}">
    <title>@yield('title', 'Soldier') Password Manager</title>
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
</head>

<body x-data>

<nav class="navbar">
    <a href="{{ route('welcome') }}" class="navbar-logo">
        <span class="s-logo-ring"><img src="{{ asset('assets/Soldier-Logo.png') }}" alt="Soldier Logo" class="logo-img"></span>
        <span>SOLDIER</span>
    </a>
    <div class="navbar-links">
        <x-soldier.theme-toggle />
        <a href="{{ route('pricing') }}" class="btn-nav-connexion {{ request()->routeIs('pricing') ? 'is-active' : '' }}">Tarifs</a>
        <a href="{{ route('connexion') }}" class="btn-nav-connexion {{ request()->routeIs('connexion*') ? 'is-active' : '' }}">Connexion</a>
        <a href="{{ route('inscription') }}" class="btn-nav-inscription" aria-label="Créer un compte">Créer<span class="s-long">&nbsp;un compte</span></a>
    </div>
</nav>

<div class="page-content" style="padding-top: 66px;">
    @yield('content')
</div>

@if(session('toast'))
    <div data-toast="{{ json_encode(session('toast')) }}" hidden></div>
@endif
</body>
</html>
