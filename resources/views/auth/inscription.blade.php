@extends('layouts.public')
@section('title', 'Inscription')

@section('content')
    <div class="s-auth">
        <x-soldier.auth-panel kicker="" title="VOTRE COFFRE BLINDÉ" neon="EN 30 SECONDES">
            <ol style="list-style: none; display: flex; flex-direction: column; gap: 10px; width: 100%; max-width: 400px; text-align: left;">
                <li class="s-enroll-step"><span class="s-step-num">01</span><div><p style="font-size: 0.85rem; color: var(--text-primary);">Créez votre identifiant</p><p style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">Email et mot de passe de connexion.</p></div></li>
                <li class="s-enroll-step" style="animation-delay: 2s;"><span class="s-step-num" style="animation-delay: 2s;">02</span><div><p style="font-size: 0.85rem; color: var(--text-primary);">Forgez votre master password</p><p style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">La clé de votre coffre. Personne ne pourra la récupérer.</p></div></li>
                <li class="s-enroll-step" style="animation-delay: 4s;"><span class="s-step-num" style="animation-delay: 4s;">03</span><div><p style="font-size: 0.85rem; color: var(--text-primary);">Coffre scellé et prêt</p><p style="font-size: 0.75rem; color: var(--text-muted); margin-top: 4px;">Créé automatiquement à l'inscription.</p></div></li>
            </ol>
        </x-soldier.auth-panel>

        <div class="s-auth-main">
            <div class="s-auth-box s-orbit-border" style="max-width: 480px;" x-data="inscriptionForm()">
                <div>
                    <h1 style="font-size: 1.65rem; font-weight: 400; color: var(--text-primary); margin-bottom: 10px;">Créer votre compte</h1>
                    <p style="color: var(--text-muted); font-size: 0.85rem;">Votre coffre chiffré en 30 secondes</p>
                </div>

                <form method="POST" action="{{ route('inscription.post') }}" @submit.prevent="soumettre($event)" novalidate>
                    @csrf

                    <div style="margin-bottom: 16px;">
                        <label for="name">Nom complet</label>
                        <input type="text" id="name" name="name"
                               class="input" :class="erreurs.name && 'input-error'"
                               placeholder="Livaï Ackerman"
                               autocomplete="name" autofocus>
                        <p class="error-msg" x-show="erreurs.name" x-cloak x-text="erreurs.name"></p>
                    </div>

                    <div style="margin-bottom: 16px;">
                        <label for="email">Adresse email</label>
                        <input type="email" id="email" name="email"
                               class="input" :class="erreurs.email && 'input-error'"
                               placeholder="sergent@soldier.com"
                               autocomplete="email">
                        <p class="error-msg" x-show="erreurs.email" x-cloak x-text="erreurs.email"></p>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; margin-bottom: 20px;">
                        <div>
                            <label for="password">Mot de passe</label>
                            <div style="position: relative;">
                                <input :type="showPass ? 'text' : 'password'" id="password" name="password"
                                       class="input" :class="erreurs.password && 'input-error'"
                                       placeholder="••••••••" autocomplete="new-password"
                                       style="padding-right: 48px;">
                                <button type="button" @click="showPass = !showPass" class="eye-btn" aria-label="Afficher ou masquer le mot de passe">
                                    <svg x-show="!showPass" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    <svg x-show="showPass" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                                </button>
                            </div>
                            <p class="error-msg" x-show="erreurs.password" x-cloak x-text="erreurs.password"></p>
                        </div>

                        <div>
                            <label for="password_confirmation">Confirmer le mot de passe</label>
                            <div style="position: relative;">
                                <input :type="showPassConfirm ? 'text' : 'password'"
                                       id="password_confirmation" name="password_confirmation"
                                       class="input" placeholder="••••••••"
                                       autocomplete="new-password" style="padding-right: 48px;">
                                <button type="button" @click="showPassConfirm = !showPassConfirm" class="eye-btn" aria-label="Afficher ou masquer la confirmation">
                                    <svg x-show="!showPassConfirm" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                    <svg x-show="showPassConfirm" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="s-keybox" style="margin-bottom: 20px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 8px;">
                            <label for="master_password" style="margin-bottom: 0; color: var(--neon-soft);">Master Password</label>
                            <span class="s-tag" style="font-size: 10px; color: var(--neon-soft);">Chiffre votre coffre</span>
                        </div>
                        <div style="position: relative;">
                            <input
                                :type="showMaster ? 'text' : 'password'"
                                id="master_password"
                                class="input" :class="erreurs.master_password && 'input-error'"
                                placeholder="••••••••" autocomplete="off"
                                style="padding-right: 48px; border-color: rgb(var(--c-vert) / 0.35);"
                                x-model="masterPassword"
                                @input="calculerEntropie()"
                            >
                            <button type="button" @click="showMaster = !showMaster" class="eye-btn" aria-label="Afficher ou masquer le master password">
                                <svg x-show="!showMaster" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg x-show="showMaster" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>
                        <p class="error-msg" x-show="erreurs.master_password" x-cloak x-text="erreurs.master_password"></p>
                        <div style="margin-top: 12px;">
                            <label for="master_password_confirmation">Confirmer le master password</label>
                            <input :type="showMaster ? 'text' : 'password'" id="master_password_confirmation" class="input"
                                   :class="erreurs.master_password_confirmation && 'input-error'"
                                   placeholder="••••••••" autocomplete="off" x-model="masterConfirmation"
                                   style="border-color: rgb(var(--c-vert) / 0.35);">
                            <p class="error-msg" x-show="erreurs.master_password_confirmation" x-cloak x-text="erreurs.master_password_confirmation"></p>
                        </div>

                        <div x-show="masterPassword.length > 0" style="margin-top: 12px;" x-transition>
                            <div style="display: flex; gap: 4px; height: 5px; margin-bottom: 8px;">
                                <template x-for="i in 5" :key="i">
                                    <div style="flex: 1; border-radius: 3px; transition: background 0.35s, box-shadow 0.35s;"
                                         :style="i <= forceSegments ? { background: forceColor, boxShadow: '0 0 10px ' + forceColor } : { background: 'var(--ligne)', boxShadow: 'none' }">
                                    </div>
                                </template>
                            </div>
                            <div class="s-mono" style="display: flex; justify-content: space-between; font-size: 0.72rem;">
                                <span style="color: var(--text-muted);">Entropie : <span :style="{ color: forceColor }" x-text="entropie + ' bits'"></span></span>
                                <span :style="{ color: forceColor }" x-text="forceLabel"></span>
                            </div>
                            <p x-show="conseil" style="font-size: 0.72rem; color: var(--text-muted); margin-top: 6px;" x-text="conseil"></p>
                        </div>

                        <div style="display: flex; gap: 10px; align-items: flex-start; margin-top: 14px; padding: 12px 14px; border-radius: 9px; background: rgb(var(--c-jaune) / 0.12); border: 1px solid rgb(var(--c-jaune) / 0.35);">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--teinte-jaune)" stroke-width="2" style="flex-shrink:0; margin-top:2px;"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                            <p style="font-size: 0.75rem; color: var(--text-secondary); margin: 0; line-height: 1.6;">
                                Le master password ne quitte jamais ce navigateur : vos clés y sont générées et chiffrées avant l'envoi. Si vous le perdez, personne (pas même Soldier) ne peut récupérer vos données.
                            </p>
                        </div>
                    </div>

                    <p class="s-mono" x-show="busy" x-cloak x-text="etape" style="font-size: 0.75rem; color: var(--neon-soft); margin-bottom: 10px;"></p>
                    <button type="submit" class="btn-primary" style="width: 100%; min-height: 50px;" :disabled="busy">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3z"/>
                        </svg>
                        Créer mon compte
                    </button>
                </form>

                <div style="display: flex; align-items: center; gap: 14px;">
                    <span style="flex: 1; height: 1px; background: var(--border);"></span>
                    <span class="s-tag" style="color: var(--text-muted);">ou s'inscrire avec</span>
                    <span style="flex: 1; height: 1px; background: var(--border);"></span>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 10px;">
                    <a href="{{ route('auth.github.redirect') }}" class="s-btn-oauth">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M12 0C5.374 0 0 5.373 0 12c0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23A11.509 11.509 0 0 1 12 5.803c1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576C20.566 21.797 24 17.3 24 12c0-6.627-5.373-12-12-12z"/>
                        </svg>
                        Continuer avec GitHub
                    </a>

                    <a href="{{ route('auth.google.redirect') }}" class="s-btn-oauth">
                        <svg width="20" height="20" viewBox="0 0 24 24">
                            <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
                            <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
                            <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"/>
                            <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>
                        </svg>
                        Continuer avec Google
                    </a>
                </div>

                <p style="text-align: center; font-size: 0.82rem; color: var(--text-secondary);">
                    Déjà un compte ?
                    <a href="{{ route('connexion') }}" style="color: var(--accent-bright); text-decoration: none;">Se connecter →</a>
                </p>
            </div>
        </div>
    </div>

@endsection
