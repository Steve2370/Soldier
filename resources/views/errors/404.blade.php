@extends('errors.layout')

@section('title', 'Page introuvable')

@section('content')
    <x-soldier.emblem :size="120" />

    <span class="s-chip s-chip-w">Erreur 404 · Signal perdu</span>

    <p class="s-error-code s-neon-blue" aria-hidden="true">404</p>

    <h1 class="s-error-title">Cette page n'existe pas.</h1>

    <p class="s-error-text">
        L'adresse est peut-être mal saisie, ou la page a été déplacée.
        Votre coffre, lui, n'a pas bougé.
    </p>

    <p class="s-error-path"><span>GET</span> /{{ \Illuminate\Support\Str::limit(ltrim(rawurldecode(request()->path()), '/'), 80) }}</p>

    <div class="s-error-actions">
        <a href="{{ url('/') }}" class="btn-primary">Retour à l'accueil</a>
        <a href="{{ url('/dashboard') }}" class="btn-secondary">Ouvrir mon coffre</a>
    </div>
@endsection
