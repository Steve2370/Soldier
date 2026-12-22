@extends('layouts.public')
@section('title', 'Mot de passe oublié')

@section('content')
    <div class="s-centered">
        <x-soldier.backdrop :locks="5" />

        <div class="s-auth-box s-orbit-border">
            @if(session('lien_demande'))
                <div role="status">
                    <h1 style="font-size: 1.65rem; font-weight: 400; color: var(--text-primary); margin-bottom: 10px;">Vérifiez vos courriels</h1>
                    <p style="color: var(--text-secondary); font-size: 0.85rem; line-height: 1.7;">
                        Si un compte existe avec l’adresse <strong class="s-mono" style="color: var(--text-primary); font-weight: 400; overflow-wrap: anywhere;">{{ session('lien_demande') }}</strong>, un lien vient de lui être envoyé. Il est valable 30 minutes.
                    </p>
                </div>
                <p style="color: var(--text-muted); font-size: 0.8rem; line-height: 1.6;">Rien reçu après quelques minutes ? Regardez dans vos indésirables, puis <a href="{{ route('mot-de-passe.oublie') }}" style="color: var(--accent-bright);">recommencez</a>. Utilisez toujours le dernier courriel reçu.</p>
            @else
                <div>
                    <h1 style="font-size: 1.65rem; font-weight: 400; color: var(--text-primary); margin-bottom: 10px;">Mot de passe oublié</h1>
                    <p style="color: var(--text-muted); font-size: 0.85rem; line-height: 1.6;">Recevez par courriel un lien pour choisir un nouveau mot de passe de connexion.</p>
                </div>

                <form method="POST" action="{{ route('mot-de-passe.oublie.post') }}">
                    @csrf
                    <div style="margin-bottom: 20px;">
                        <label for="email">Adresse email</label>
                        <input type="email" id="email" name="email" required
                               class="input @error('email') input-error @enderror"
                               value="{{ old('email', $email) }}"
                               placeholder="sergent@soldier.com" autocomplete="email" autofocus
                               @error('email') aria-invalid="true" aria-describedby="email-erreur" @enderror>
                        @error('email')
                        <p class="error-msg" id="email-erreur"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>{{ $message }}</p>
                        @enderror
                    </div>
                    <button type="submit" class="btn-primary" style="width: 100%; min-height: 50px;">Recevoir le lien</button>
                </form>
            @endif

            <x-soldier.master-password-notice>
                Vous avez oublié votre <strong style="font-weight: 600; color: var(--text-primary);">master password</strong> ? Aucun lien ne peut le remplacer : personne, pas même Soldier, ne peut ouvrir votre coffre sans lui.
            </x-soldier.master-password-notice>

            <p style="text-align: center; font-size: 0.8rem;"><a href="{{ route('connexion') }}" style="color: var(--text-muted); text-decoration: none;">← Retour à la connexion</a></p>
        </div>
    </div>
@endsection
