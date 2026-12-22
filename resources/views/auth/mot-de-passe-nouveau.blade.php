@extends('layouts.public')
@section('title', 'Nouveau mot de passe')

@section('content')
    <div class="s-centered">
        <x-soldier.backdrop :locks="5" />

        <div class="s-auth-box s-orbit-border" x-data="{ showPass: false }">
            <div>
                <h1 style="font-size: 1.65rem; font-weight: 400; color: var(--text-primary); margin-bottom: 10px;">Nouveau mot de passe</h1>
                <p style="color: var(--text-muted); font-size: 0.85rem; line-height: 1.6;">Pour le compte <span class="s-mono" style="color: var(--text-primary); overflow-wrap: anywhere;">{{ $email }}</span>. Tous vos appareils et l’extension seront déconnectés.</p>
            </div>

            <form method="POST" action="{{ route('mot-de-passe.nouveau.post') }}">
                @csrf
                {{-- Pour que le gestionnaire de mots de passe du navigateur associe le bon compte. --}}
                <input type="email" value="{{ $email }}" autocomplete="username" readonly hidden>

                <div style="margin-bottom: 16px;">
                    <label for="nouveau_mot_de_passe">Nouveau mot de passe</label>
                    <div style="position: relative;">
                        <input :type="showPass ? 'text' : 'password'" type="password" id="nouveau_mot_de_passe" name="nouveau_mot_de_passe" required
                               class="input @error('nouveau_mot_de_passe') input-error @enderror"
                               placeholder="••••••••" autocomplete="new-password" autofocus style="padding-right: 50px;"
                               aria-describedby="regle-mot-de-passe @error('nouveau_mot_de_passe') mot-de-passe-erreur @enderror"
                               @error('nouveau_mot_de_passe') aria-invalid="true" @enderror>
                        <button type="button" @click="showPass = !showPass" class="eye-btn" aria-label="Afficher ou masquer le mot de passe">
                            <svg x-show="!showPass" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg x-show="showPass" x-cloak width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                        </button>
                    </div>
                    @error('nouveau_mot_de_passe')
                    <p class="error-msg" id="mot-de-passe-erreur"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink: 0;" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>{{ $message }}</p>
                    @enderror
                    <p id="regle-mot-de-passe" style="font-size: 0.75rem; color: var(--text-muted); margin-top: 8px;">12 caractères au minimum, différent de votre master password.</p>
                </div>

                <div style="margin-bottom: 20px;">
                    <label for="nouveau_mot_de_passe_confirmation">Confirmer le mot de passe</label>
                    <input :type="showPass ? 'text' : 'password'" type="password" id="nouveau_mot_de_passe_confirmation" name="nouveau_mot_de_passe_confirmation" required
                           class="input" placeholder="••••••••" autocomplete="new-password">
                </div>

                <button type="submit" class="btn-primary" style="width: 100%; min-height: 50px;">Changer le mot de passe</button>
            </form>

            <x-soldier.master-password-notice>
                Votre coffre ne change pas, votre master password non plus. Soldier vous le demandera juste après la connexion.
            </x-soldier.master-password-notice>
        </div>
    </div>
@endsection
