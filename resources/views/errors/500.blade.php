@extends('errors.layout')

@section('title', 'Erreur du serveur')

@section('content')
    <x-soldier.emblem :size="120" class="s-emblem-danger" />

    <span class="s-chip s-chip-r">Erreur 500 · Incident serveur</span>

    <p class="s-error-code s-neon-danger" aria-hidden="true">500</p>

    <h1 class="s-error-title">Le serveur a flanché.</h1>

    <p class="s-error-text">
        Une erreur inattendue s'est produite de notre côté. Vos données restent
        chiffrées : le serveur ne peut pas les lire, même quand il plante.
        Réessayez dans un instant.
    </p>

    <div class="s-error-actions">
        @if (request()->isMethod('GET'))
            <a href="{{ url()->current() }}" class="btn-primary">Réessayer</a>
            <a href="{{ url('/') }}" class="btn-secondary">Retour à l'accueil</a>
        @else
            <a href="{{ url('/') }}" class="btn-primary">Retour à l'accueil</a>
        @endif
    </div>

    <p class="s-error-foot">Le problème a été enregistré</p>
@endsection
