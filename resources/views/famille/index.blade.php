@extends('layouts.app')
@section('content')
    <div x-data="famille" data-props="{{ json_encode(['coffreId' => $familyVaultId, 'proprietaire' => (bool) $group]) }}" style="max-width:980px;">

        <div class="s-page-head">
            <div>
                <h1 style="margin-top: 10px;">Famille</h1>
                <p class="s-sub">Gérez votre groupe et vos secrets partagés</p>
            </div>
            @if(auth()->user()->hasFamilyPlan())
                <span class="s-chip s-chip-ok"><span class="s-dot" aria-hidden="true"></span>Plan Famille actif</span>
            @endif
        </div>

        @foreach($invitations as $invitation)
            <div class="card" style="border-color: rgb(var(--c-bleu) / 0.4); margin-bottom: 16px; padding: 18px 20px; display:flex; flex-wrap:wrap; gap:14px; align-items:center; justify-content:space-between;">
                <p style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.6; margin:0; flex:1 1 280px;">
                    <strong style="color: var(--text-primary);">{{ $invitation->group->owner->name }}</strong> ({{ $invitation->group->owner->email }}) vous invite dans son groupe Famille.
                    N'acceptez que si vous connaissez cette personne : elle pourra partager des mots de passe avec vous.
                </p>
                <div style="display:flex; gap:8px;">
                    <form method="POST" action="{{ route('famille.invitations.accepter', $invitation) }}">
                        @csrf
                        <button type="submit" class="btn-primary" style="min-height:38px;">Accepter</button>
                    </form>
                    <form method="POST" action="{{ route('famille.invitations.refuser', $invitation) }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn-secondary" style="min-height:38px;">Refuser</button>
                    </form>
                </div>
            </div>
        @endforeach

        <div role="tablist" style="display:flex; flex-wrap:wrap; gap:6px; padding:5px; border-radius:10px; background:rgb(var(--c-champ) / .9); border:1px solid var(--border); margin-bottom:24px; width:fit-content; max-width:100%;">
            <button @click="onglet='groupe'"
                    role="tab" class="s-tab" :class="onglet==='groupe' && 's-tab-active'" :aria-selected="onglet==='groupe'">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                Groupe
            </button>
            <button @click="onglet='coffre'"
                    role="tab" class="s-tab" :class="onglet==='coffre' && 's-tab-active'" :aria-selected="onglet==='coffre'">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                Coffre famille
                @if(auth()->user()->hasFamilyPlan())
                    <span style="background:rgb(var(--c-vert) / 0.1); color:var(--neon); border-radius:20px; padding:1px 7px; font-size:0.65rem; ">ACTIF</span>
                @endif
            </button>
        </div>

        <div x-show="onglet==='groupe'" x-transition>
            @php $hasGroup = $group || $membership; @endphp

            @if(!$hasGroup)
                <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:48px 32px; text-align:center;">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="rgb(var(--c-bleu) / 0.3)" stroke-width="1.5" style="margin:0 auto 16px; display:block;"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    <h2 style="font-size:1rem; color:var(--text-primary); margin-bottom:8px;">Vous n'appartenez à aucun groupe</h2>
                    <p style="font-size:0.85rem; color:var(--text-muted); line-height:1.6;">{{ auth()->user()->hasFamilyPlan() ? 'Votre accès Famille est actif. Créez votre groupe pour inviter vos proches.' : 'Activez le plan Famille pour créer votre groupe, ou demandez à être invité par un membre existant.' }}</p>
                    <button @click="onglet='coffre'" class="btn-primary" style="margin-top:20px;">
                        {{ auth()->user()->hasFamilyPlan() ? 'Créer mon groupe famille →' : 'Activer le plan Famille →' }}
                    </button>
                </div>

            @else
                @php $currentGroup = $group ?? $membership->group; @endphp
                @if($group && $rotationRequise)
                    <div class="card" style="border-color: rgb(var(--c-jaune) / 0.4); margin-bottom: 16px; padding: 14px 18px;">
                        <p style="font-size: 0.8rem; color: var(--teinte-jaune); line-height: 1.6;">Un membre a quitté le groupe : il a pu garder la clé du coffre Famille. Le renouvellement de cette clé arrive dans la prochaine mise à jour de Soldier ; en attendant, changez les mots de passe sensibles qu'il connaissait.</p>
                    </div>
                @endif

                @include('famille.partials.orbite', ['membres' => $currentGroup->members])

                <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:24px; margin-bottom:20px;">
                    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:20px;">
                        <div>
                            <h2 style="font-size:1rem; color:var(--text-primary); margin-bottom:3px;">{{ $currentGroup->nom }}</h2>
                            <p style="font-size:0.75rem; color:var(--text-muted);">{{ $currentGroup->members->count() }} / 6 membres</p>
                        </div>
                        @if($group)
                            <span style="background:rgb(var(--c-bleu) / 0.1); border:1px solid rgb(var(--c-bleu) / 0.3); border-radius:20px; padding:4px 12px; font-size:0.72rem; color:var(--accent-ultra);">PROPRIÉTAIRE</span>
                        @else
                            <span style="background:rgb(var(--c-voile) / 0.05); border:1px solid var(--border); border-radius:20px; padding:4px 12px; font-size:0.72rem; color:var(--text-muted);">MEMBRE</span>
                        @endif
                    </div>

                    <div style="background:rgb(var(--c-voile) / 0.05); border-radius:4px; height:4px; margin-bottom:20px; overflow:hidden;">
                        <div style="background:linear-gradient(90deg,var(--accent),var(--neon)); box-shadow:0 0 10px rgb(var(--c-vert) / .6); height:100%; width:{{ ($currentGroup->members->count() / 6) * 100 }}%; border-radius:4px;"></div>
                    </div>

                    <div style="display:flex; flex-direction:column; gap:8px; margin-bottom:20px;">
                        @foreach($currentGroup->members as $member)
                            <div style="background:rgb(var(--c-champ) / .85); border:1px solid {{ $member->role === 'owner' ? 'rgb(var(--c-bleu) / 0.25)' : 'rgb(var(--c-voile) / 0.05)' }}; border-radius:10px; padding:11px 14px; display:flex; align-items:center; gap:12px;">
                                <div style="width:36px; height:36px; border-radius:50%; background:{{ $member->role === 'owner' ? 'var(--accent)' : 'var(--bg-card)' }}; border:1px solid {{ $member->role === 'owner' ? 'rgb(var(--c-bleu) / 0.4)' : 'var(--border)' }}; display:flex; align-items:center; justify-content:center; font-size:0.8rem; color:{{ $member->role === 'owner' ? '#fff' : 'var(--text-fort)' }}; flex-shrink:0; overflow:hidden;">
                                    @if($member->user->avatar)
                                        <img src="{{ Storage::url($member->user->avatar) }}" style="width:100%; height:100%; object-fit:cover;">
                                    @elseif($member->user->avatar_url)
                                        <img src="{{ $member->user->avatar_url }}" style="width:100%; height:100%; object-fit:cover;">
                                    @else
                                        {{ strtoupper(substr($member->user->name, 0, 1)) }}
                                    @endif
                                </div>
                                <div style="flex:1; min-width:0;">
                                    <div style="display:flex; align-items:center; gap:6px;">
                                        <span style="font-size:0.875rem; color:var(--text-primary);">{{ $member->user->name }}</span>
                                        @if($member->role === 'owner')
                                            <span style="font-size:0.65rem; color:var(--accent-ultra); background:rgb(var(--c-bleu) / 0.1); border-radius:20px; padding:1px 6px;">OWNER</span>
                                        @endif
                                    </div>
                                    <div style="font-size:0.72rem; color:var(--text-muted);">{{ $member->user->email }}</div>
                                </div>
                                <span style="font-size:0.72rem; color:var(--text-muted);">{{ in_array($member->id, $enAttente, true) ? 'En attente de réponse' : $member->joined_at?->diffForHumans() }}</span>
                                @if($group && $member->role !== 'owner')
                                    <form method="POST" action="{{ route('famille.retirer', $member) }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn-danger" style="min-height:36px; padding:0 12px; font-size:0.72rem;">Retirer</button>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    @if($group && !$currentGroup->isFull())
                        <div style="border-top:1px solid var(--border); padding-top:16px;">
                            <form @submit.prevent="inviter()" style="display:flex; gap:10px; flex-wrap:wrap;">
                                <input type="email" x-model="email" placeholder="Inviter par email..."
                                       class="input" aria-label="Adresse email à inviter" style="flex:1;">
                                <button type="submit" class="btn-primary" :disabled="busy">
                                    <span x-text="busy ? 'Chiffrement…' : 'Inviter →'"></span>
                                </button>
                                <p class="error-msg" role="alert" x-show="erreur" x-cloak x-text="erreur" style="flex-basis:100%;"></p>
                            </form>
                        </div>
                    @elseif($membership)
                        <div style="border-top:1px solid var(--border); padding-top:14px; display:flex; align-items:center; justify-content:space-between;">
                            <p style="font-size:0.8rem; color:var(--text-muted);">Vous souhaitez quitter ce groupe ?</p>
                            <form method="POST" action="{{ route('famille.quitter') }}">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn-danger" style="min-height:36px; padding:0 12px; font-size:0.72rem;">Quitter</button>
                            </form>
                        </div>
                    @endif
                </div>

                <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:24px; margin-top:16px;">
                    <h3 style="font-size:0.9rem; color:var(--text-primary); margin-bottom:16px; display:flex; align-items:center; gap:8px;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--accent-ultra)" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        Secrets du coffre famille
                    </h3>
                    <p x-show="chargement" class="s-mono" style="font-size:0.75rem; color:var(--neon-soft);">Déchiffrement dans ce navigateur…</p>
                    <template x-for="item in elements" :key="item.id">
                        <div style="background:rgb(var(--c-champ) / .85); border:1px solid var(--border); border-radius:10px; padding:12px 16px; margin-bottom:8px; display:flex; align-items:center; gap:12px;">
                            <div style="width:36px; height:36px; background:rgb(var(--c-bleu) / 0.1); border-radius:8px; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                <span style="font-size:0.8rem; color:var(--accent-ultra);" x-text="initiale(item)"></span>
                            </div>
                            <div style="flex:1; min-width:0;">
                                <div style="font-size:0.875rem; color:var(--text-primary);" x-text="libelle(item)"></div>
                                <div style="font-size:0.72rem; color:var(--text-muted);" x-text="sousTitre(item)"></div>
                            </div>
                            <div style="display:flex; gap:6px;">
                                <a :href="'/services/' + item.id" class="btn-secondary" style="min-height:36px; padding:0 14px; font-size:0.72rem;">Voir →</a>
                                <button x-show="proprietaire" type="button" class="btn-danger" style="min-height:36px; padding:0 12px; font-size:0.72rem;" @click="supprimer(item)" aria-label="Supprimer">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                </button>
                            </div>
                        </div>
                    </template>
                    <div x-show="!chargement && elements.length === 0" style="text-align:center; padding:24px; border:1px dashed rgb(var(--c-bleu) / 0.2); border-radius:10px;">
                        <p style="font-size:0.85rem; color:var(--text-muted);">Aucun secret dans le coffre famille pour l'instant.</p>
                        <p style="font-size:0.75rem; color:var(--text-muted); margin-top:4px;">Ajoutez des services depuis le dashboard en choisissant le coffre <strong style="color:var(--accent-ultra);">Famille</strong>.</p>
                    </div>
                </div>

            @endif
        </div>

        <div x-show="onglet==='coffre'" x-transition>
            @if(auth()->user()->hasFamilyPlan())

                @if(!$group && !$membership)
                    <div style="background:rgb(var(--c-relief) / .9); border:1px solid rgb(var(--c-bleu) / 0.35); border-radius:16px; padding:48px 40px; text-align:center;">
                        <div style="width:72px; height:72px; background:rgb(var(--c-bleu) / 0.08); border:1px solid rgb(var(--c-bleu) / 0.2); border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 24px;">
                            <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="var(--accent-ultra)" stroke-width="1.5"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                        </div>
                        <h2 style="font-size:1.25rem; color:var(--text-primary); margin-bottom:12px;">Créez votre groupe famille</h2>
                        <p style="font-size:0.875rem; color:var(--text-muted); margin-bottom:32px; line-height:1.7; max-width:400px; margin-left:auto; margin-right:auto;">
                            Un coffre familial partagé sera créé automatiquement. Invitez jusqu'à 5 membres.
                        </p>
                        <button type="button" class="btn-primary" @click="creerGroupe()" :disabled="busy">
                            <span x-text="busy ? 'Création de la clé…' : 'Créer mon groupe →'"></span>
                        </button>
                        <p class="error-msg" role="alert" x-show="erreur" x-cloak x-text="erreur" style="margin-top:12px;"></p>
                    </div>

                @elseif($group)
                    <div class="s-stagger" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(160px, 1fr)); gap:14px; margin-bottom:20px;">
                        <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:16px 18px;">
                            <div style="font-size:1.75rem; color:var(--accent-ultra);">{{ $group->members->count() }}</div>
                            <div style="font-size:0.75rem; color:var(--text-muted);">/ 6 membres</div>
                        </div>
                        <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:16px 18px;">
                            <div style="font-size:1.75rem; color:var(--accent-ultra);">{{ max(0, 6 - $group->members->count()) }}</div>
                            <div style="font-size:0.75rem; color:var(--text-muted);">places libres</div>
                        </div>
                        <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:16px 18px;">
                            <div style="font-size:1.75rem; color:var(--accent-ultra);">{{ max(0, $group->members->count() - 1) }}</div>
                            <div style="font-size:0.75rem; color:var(--text-muted);">membres invités</div>
                        </div>
                    </div>

                    <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:24px; margin-bottom:16px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px;">
                            <div>
                                <h2 style="font-size:1rem; color:var(--text-primary); margin-bottom:3px;">{{ $group->nom }}</h2>
                                <p style="font-size:0.75rem; color:var(--text-muted);">Créé le {{ $group->created_at->format('d/m/Y') }}</p>
                            </div>
                            <span style="background:rgb(var(--c-vert) / 0.1); border:1px solid rgb(var(--c-vert) / 0.3); border-radius:20px; padding:4px 12px; font-size:0.72rem; color:var(--neon);">PROPRIÉTAIRE</span>
                        </div>

                        <div style="background:rgb(var(--c-voile) / 0.04); border-radius:4px; height:4px; margin-bottom:20px; overflow:hidden;">
                            <div style="background:linear-gradient(90deg,var(--accent),var(--neon)); box-shadow:0 0 10px rgb(var(--c-vert) / .6); height:100%; width:{{ ($group->members->count() / 6) * 100 }}%;"></div>
                        </div>

                        <div style="display:flex; flex-direction:column; gap:8px; margin-bottom:20px;">
                            @foreach($group->members as $member)
                                <div style="background:rgb(var(--c-champ) / .85); border:1px solid {{ $member->role === 'owner' ? 'rgb(var(--c-bleu) / 0.25)' : 'rgb(var(--c-voile) / 0.05)' }}; border-radius:10px; padding:10px 14px; display:flex; align-items:center; gap:12px;">
                                    <div style="width:34px; height:34px; border-radius:50%; background:{{ $member->role === 'owner' ? 'var(--accent)' : 'var(--bg-card)' }}; display:flex; align-items:center; justify-content:center; font-size:0.78rem; color:{{ $member->role === 'owner' ? '#fff' : 'var(--text-fort)' }}; flex-shrink:0; overflow:hidden;">
                                        @if($member->user->avatar)
                                            <img src="{{ Storage::url($member->user->avatar) }}" style="width:100%; height:100%; object-fit:cover;">
                                        @elseif($member->user->avatar_url)
                                            <img src="{{ $member->user->avatar_url }}" style="width:100%; height:100%; object-fit:cover;">
                                        @else
                                            {{ strtoupper(substr($member->user->name, 0, 1)) }}
                                        @endif
                                    </div>
                                    <div style="flex:1;">
                                        <div style="font-size:0.85rem; color:var(--text-primary);">{{ $member->user->name }}@if(in_array($member->id, $enAttente, true)) <span class="badge badge-warning">En attente</span>@endif</div>
                                        <div style="font-size:0.7rem; color:var(--text-muted);">{{ $member->user->email }}</div>
                                    </div>
                                    @if($member->role !== 'owner')
                                        <form method="POST" action="{{ route('famille.retirer', $member) }}">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn-danger" style="min-height:36px; padding:0 12px; font-size:0.72rem;">Retirer</button>
                                        </form>
                                    @endif
                                </div>
                            @endforeach
                        </div>

                        @if(!$group->isFull())
                            <div style="border-top:1px solid var(--border); padding-top:16px;">
                                <form @submit.prevent="inviter()" style="display:flex; gap:10px; flex-wrap:wrap;">
                                <input type="email" x-model="email" placeholder="Inviter par email..."
                                       class="input" aria-label="Adresse email à inviter" style="flex:1;">
                                <button type="submit" class="btn-primary" :disabled="busy">
                                    <span x-text="busy ? 'Chiffrement…' : 'Inviter →'"></span>
                                </button>
                                <p class="error-msg" role="alert" x-show="erreur" x-cloak x-text="erreur" style="flex-basis:100%;"></p>
                            </form>
                            </div>
                        @endif
                    </div>

                    @if($group->coffre_id)
                        <div style="background:rgb(var(--c-bleu) / 0.05); border:1px solid rgb(var(--c-bleu) / 0.2); border-radius:12px; padding:16px 20px; display:flex; align-items:center; gap:14px;">
                            <div style="width:40px; height:40px; background:rgb(var(--c-bleu) / 0.1); border-radius:9px; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--accent-ultra)" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                            </div>
                            <div style="flex:1;">
                                <div style="font-size:0.875rem; color:var(--text-primary); margin-bottom:2px;">Coffre "Famille" actif</div>
                                <div style="font-size:0.75rem; color:var(--text-muted);">Tous les membres ont accès. Ajoutez vos services depuis le dashboard.</div>
                            </div>
                            <a href="{{ route('dashboard') }}" class="btn-secondary" style="min-height:36px; padding:0 14px; font-size:0.72rem;">
                                Voir →
                            </a>
                        </div>
                    @endif

                @elseif($membership)
                    <div style="background:rgb(var(--c-carte) / .86); border:1px solid var(--border); border-radius:14px; padding:32px; text-align:center;">
                        <p style="font-size:0.85rem; color:var(--text-muted); margin-bottom:4px;">Vous êtes membre du groupe de</p>
                        <p style="font-size:1.1rem; color:var(--text-primary); margin-bottom:20px;">{{ $membership->group->owner->name }}</p>
                        <a href="{{ route('dashboard') }}" class="btn-primary">
                            Voir le coffre familial →
                        </a>
                    </div>
                @endif

            @else
                <div style="background:rgb(var(--c-relief) / .9); border:1px solid rgb(var(--c-bleu) / 0.35); border-radius:16px; padding:48px 40px; text-align:center;">
                    <div style="width:72px; height:72px; background:rgb(var(--c-bleu) / 0.08); border:1px solid rgb(var(--c-bleu) / 0.15); border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 24px;">
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="var(--accent-ultra)" stroke-width="1.5"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    </div>
                    <span style="background:rgb(var(--c-bleu) / 0.1); border:1px solid rgb(var(--c-bleu) / 0.3); border-radius:20px; padding:4px 14px; font-size:0.72rem; color:var(--accent-ultra); letter-spacing:0.06em; display:inline-block; margin-bottom:16px;">PLAN FAMILLE</span>
                    <h2 style="font-size:1.25rem; color:var(--text-primary); margin-bottom:12px;">Activez le plan Famille</h2>
                    <p style="font-size:0.875rem; color:var(--text-muted); margin-bottom:12px; line-height:1.7; max-width:420px; margin-left:auto; margin-right:auto;">
                        Partagez Soldier avec votre famille. Un coffre commun créé automatiquement, accès immédiat pour tous les membres.
                    </p>
                    <div style="display:flex; justify-content:center; gap:20px; margin-bottom:32px; flex-wrap:wrap;">
                        @foreach(['Coffre familial commun','Jusqu\'à 6 membres','Partage automatique','3,99$/mois'] as $feat)
                            <div style="display:flex; align-items:center; gap:6px; font-size:0.8rem; color:var(--text-muted);">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--accent-ultra)" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                {{ $feat }}
                            </div>
                        @endforeach
                    </div>
                    <a href="{{ route('pricing') }}" class="btn-primary">
                        Commencer — 3,99$/mois →
                    </a>
                    <p style="font-size:0.75rem; color:var(--text-muted); margin-top:12px;">Annulable à tout moment · Paiement sécurisé par Stripe</p>
                </div>
            @endif
        </div>

    </div>
@endsection
