@extends('layouts.public')
@section('title', $nouveau ? 'Créer votre master password' : 'Déverrouiller le coffre')

@section('content')
    <div class="s-auth">
        <x-soldier.auth-panel :emblem="false" kicker="" title="LE SERVEUR GARDE" neon="VOUS SEUL OUVREZ">
            <div class="s-unlock" aria-hidden="true">
                <span class="s-pulse"></span>
                <svg viewBox="0 0 64 64"><path class="s-shackle" d="M20 30V20a12 12 0 0 1 24 0v10"/><rect x="12" y="30" width="40" height="28" rx="5"/><circle cx="32" cy="42" r="4"/><path d="M32 46v5"/></svg>
            </div>
            <ul class="s-terminal" style="max-width: 380px; width: 100%;" aria-hidden="true">
                <li><span class="pr">&gt;</span> compte vérifié <span class="ok">[ok]</span></li>
                <li><span class="pr">&gt;</span> argon2id · dérivation dans ce navigateur</li>
                <li><span class="pr">&gt;</span> master password envoyé au serveur <span class="ok">[jamais]</span><span class="s-caret"></span></li>
            </ul>
        </x-soldier.auth-panel>

        <div class="s-auth-main">
            <div class="s-auth-box s-orbit-border" x-data="deverrouiller(@js(['nouveau' => $nouveau, 'retour' => $retour]))">
                <ol class="s-steps" aria-label="Étapes de connexion">
                    <li class="s-step is-done"><span class="s-step-num"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg></span>Compte</li>
                    <li class="s-step-line is-done" aria-hidden="true"></li>
                    <li class="s-step is-current"><span class="s-step-num">2</span>Coffre</li>
                </ol>

                <div>
                    <h1 style="font-size: 1.65rem; font-weight: 400; color: var(--text-primary); margin-bottom: 10px;"
                        x-text="nouveau ? 'Créer votre master password' : 'Déverrouiller le coffre'">{{ $nouveau ? 'Créer votre master password' : 'Déverrouiller le coffre' }}</h1>
                    <p style="color: var(--text-muted); font-size: 0.85rem; line-height: 1.6;" x-show="!nouveau">
                        Bonjour {{ auth()->user()->name }}. Votre master password est vérifié dans ce navigateur ; il n'est jamais envoyé.
                    </p>
                    <p style="color: var(--text-muted); font-size: 0.85rem; line-height: 1.6;" x-show="nouveau" x-cloak>
                        Il chiffre votre coffre dans ce navigateur. Personne, pas même Soldier, ne peut le retrouver : notez-le en lieu sûr.
                    </p>
                </div>

                <form @submit.prevent="soumettre()" novalidate>
                    <div class="s-keybox" style="margin-bottom: 18px;" x-show="!codeRequis">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 8px;">
                            <label for="master_password" style="margin-bottom: 0; color: var(--neon-soft);">Master Password</label>
                            <span class="s-tag" style="font-size: 10px; color: var(--neon-soft);">Reste sur cet appareil</span>
                        </div>
                        <div style="position: relative;">
                            {{-- Aucun attribut name : le champ ne peut pas être soumis par un formulaire. --}}
                            <input :type="show ? 'text' : 'password'" id="master_password"
                                   class="input" placeholder="••••••••" autocomplete="current-password" autofocus
                                   x-model="password" @input="nouveau && calculerEntropie()" :disabled="busy"
                                   style="padding-right: 50px; border-color: rgba(61,245,192,0.35);">
                            <button type="button" @click="show = !show" class="eye-btn" aria-label="Afficher ou masquer le master password">
                                <svg x-show="!show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg x-show="show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>

                        <div x-show="nouveau && password.length > 0" x-cloak style="margin-top: 12px;">
                            <div style="display: flex; gap: 4px; height: 5px; margin-bottom: 8px;">
                                <template x-for="i in 5" :key="i">
                                    <div style="flex: 1; border-radius: 3px;" :style="{ background: i <= forceSegments ? forceColor : '#16283a' }"></div>
                                </template>
                            </div>
                            <div class="s-mono" style="display: flex; justify-content: space-between; font-size: 0.72rem;">
                                <span style="color: var(--text-muted);">Entropie : <span :style="{ color: forceColor }" x-text="entropie + ' bits'"></span></span>
                                <span :style="{ color: forceColor }" x-text="forceLabel"></span>
                            </div>
                        </div>

                        <div x-show="nouveau" x-cloak style="margin-top: 14px;">
                            <label for="master_password_confirmation">Confirmer le master password</label>
                            <input :type="show ? 'text' : 'password'" id="master_password_confirmation" class="input"
                                   placeholder="••••••••" autocomplete="new-password" x-model="confirmation" :disabled="busy">
                        </div>

                    </div>

                    {{-- Compte créé avant le chiffrement dans le navigateur : confirmation par courriel, une seule fois. --}}
                    <div class="s-keybox" style="margin-bottom: 18px;" x-show="codeRequis" x-cloak>
                        <label for="code_confirmation" style="color: var(--neon-soft);">Code reçu par courriel</label>
                        <p style="color: var(--text-muted); font-size: 0.8rem; line-height: 1.6; margin-bottom: 10px;">
                            Votre compte date d'avant le chiffrement dans le navigateur. Pour protéger votre coffre, confirmez une seule fois que l'adresse {{ auth()->user()->email }} est bien la vôtre.
                        </p>
                        <input type="text" id="code_confirmation" class="input" inputmode="numeric" maxlength="7"
                               placeholder="000000" autocomplete="one-time-code" x-model="code" :disabled="busy"
                               x-effect="codeRequis && !busy && $nextTick(() => $el.focus())">
                        <p role="status" x-show="info" x-text="info" style="font-size: 0.75rem; color: var(--text-muted); margin-top: 10px;"></p>
                        <button type="button" @click="envoyerCode()" :disabled="busy"
                                style="background: none; border: none; padding: 8px 0 0; color: var(--neon-soft); font-size: 0.8rem; cursor: pointer;">Renvoyer un code</button>
                    </div>

                    <p class="error-msg" role="alert" x-show="erreur" x-cloak x-text="erreur" style="margin-bottom: 14px;"></p>
                    <p class="s-mono" x-show="busy" x-cloak x-text="etape" style="font-size: 0.75rem; color: var(--neon-soft); margin-bottom: 14px;"></p>

                    <button type="submit" class="btn-primary" style="width: 100%; min-height: 50px;" :disabled="busy">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span x-text="codeRequis ? 'Confirmer le code' : (nouveau ? 'Créer mon coffre' : 'Déverrouiller')">{{ $nouveau ? 'Créer mon coffre' : 'Déverrouiller' }}</span>
                    </button>
                </form>

                <form method="POST" action="{{ route('deconnexion') }}" style="text-align: center;">
                    @csrf
                    <button type="submit" style="background: none; border: none; color: var(--text-muted); font-size: 0.8rem; cursor: pointer;">Se déconnecter</button>
                </form>
            </div>
        </div>
    </div>
@endsection
