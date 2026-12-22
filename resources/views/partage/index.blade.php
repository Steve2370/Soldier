@extends('layouts.app')
@section('title', 'Partage')

@section('content')
    @php
        $canShareFamily = auth()->user()->hasFamilyPlan() && $familyMembers->isNotEmpty();
        $coffresJs = $coffres->map(fn ($c) => ['id' => $c->id, 'nom' => $c->nom])->values();
        $envoyesJs = $elementsEnvoyes->map(fn ($p) => ['id' => $p->id, 'element_id' => $p->element_id, 'destinataire' => $p->destinataire?->name ?? '—', 'permission' => $p->permission])->values();
        $recusJs = $elementsRecus->map(fn ($p) => ['element_id' => $p->element_id, 'proprietaire' => $p->proprietaire?->name ?? '—', 'permission' => $p->permission])->values();
    @endphp
    <div x-data="partage" data-props="{{ json_encode(['coffres' => $coffresJs, 'envoyes' => $envoyesJs, 'recus' => $recusJs]) }}">

        <div class="s-page-head">
            <div>
                <h1 style="margin-top: 10px;">Partage</h1>
                <p class="s-sub">Partage par élément · clé propre chiffrée avec RSA-4096 dans votre navigateur</p>
            </div>
            <button @click="showFormulaire = !showFormulaire" class="btn-primary">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Partager des éléments
            </button>
        </div>

        <div class="card s-hud" aria-label="Fonctionnement du partage" style="padding: 24px 28px; margin-bottom: 22px; background: rgb(var(--c-relief) / 0.92);">
            <div class="s-pipeline">
                <div class="s-pipe-node"><span class="s-node s-node-1"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="8" cy="15" r="4"/><path d="m10.8 12.2 8.2-8.2M17 6l2 2M15 8l2 2"/></svg></span><span class="s-mono">clé de l’élément</span></div>
                <span class="s-pipe" aria-hidden="true"><span class="s-packet"></span></span>
                <div class="s-pipe-node"><span class="s-node s-node-2"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg></span><span class="s-mono">enveloppe RSA-4096</span></div>
                <span class="s-pipe" aria-hidden="true"><span class="s-packet" style="animation-delay: .9s;"></span></span>
                <div class="s-pipe-node"><span class="s-node s-node-3"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.5-7 8-7s8 3 8 7"/></svg></span><span class="s-mono">destinataire</span></div>
            </div>
        </div>

        <div x-show="showFormulaire" x-cloak x-transition style="margin-bottom: 24px;">
            <div class="card s-orbit-border" style="border-color: transparent;">
                <h3 style="font-size: 0.9375rem; color: var(--text-primary); margin-bottom: 18px;">Partager des éléments</h3>

                <form @submit.prevent="envoyer()" novalidate>
                    <div style="margin-bottom:18px;">
                        <label for="coffre_id">Coffre <span style="color: var(--danger);">*</span></label>
                        <select id="coffre_id" class="input" style="cursor: pointer;" x-model="coffreId">
                            <option value="">Sélectionner un coffre...</option>
                            <template x-for="c in coffres" :key="c.id">
                                <option :value="c.id" x-text="c.nom + ' (' + elementsDu(c.id).length + ')'"></option>
                            </template>
                        </select>

                        <div class="flex" x-show="coffreId" style="margin-top:10px; background:var(--bg-elevated); border:1px solid rgb(var(--c-bleu) / 0.2); border-radius:10px; padding:10px; flex-direction:column; gap:6px;">
                            <div style="font-size:0.72rem; color:var(--text-muted); letter-spacing:0.08em; text-transform:uppercase; margin-bottom:2px;">Éléments à partager</div>
                            <p x-show="chargement" class="s-mono" style="font-size:0.75rem; color:var(--neon-soft);">Déchiffrement…</p>
                            <template x-for="el in elementsDu(coffreId)" :key="el.id">
                                <label class="share-element-choice">
                                    <input type="checkbox" :value="el.id" x-model.number="selection" style="width:16px; height:16px; accent-color:var(--neon); flex-shrink:0;">
                                    <div style="flex:1; min-width:0;">
                                        <div style="font-size:0.8125rem; color:var(--text-primary);" x-text="libelle(el)"></div>
                                        <div style="font-size:0.72rem; color:var(--text-muted);" x-text="el.type"></div>
                                    </div>
                                </label>
                            </template>
                        </div>
                    </div>

                    <div style="margin-bottom:18px;">
                        <label style="font-size:0.8rem; color:var(--text-muted); display:block; margin-bottom:10px;">Partager avec</label>
                        <div style="display:flex; gap:8px; margin-bottom:16px;">
                            <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                <input type="radio" value="0" x-model="modePartage" style="width:18px; height:18px; accent-color:var(--neon);">
                                <span style="font-size:0.875rem; color:var(--text-primary);">Un utilisateur</span>
                            </label>
                            @if($canShareFamily)
                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                    <input type="radio" value="1" x-model="modePartage" style="width:18px; height:18px; accent-color:var(--neon);">
                                    <span style="font-size:0.875rem; color:var(--text-primary);">Groupe famille</span>
                                    <span class="s-chip s-chip-ok">{{ $familyMembers->count() }} membres</span>
                                </label>
                            @endif
                        </div>
                        <div x-show="modePartage === '0'">
                            <label for="email" style="font-size:0.8rem; color:var(--text-muted); display:block; margin-bottom:6px;">Email du destinataire <span style="color:var(--danger);">*</span></label>
                            <input type="email" id="email" class="input" x-model="email" placeholder="destinataire@soldier.com">
                        </div>
                        @if($canShareFamily)
                            <div class="flex" x-show="modePartage === '1'" style="flex-direction:column; gap:6px;">
                                @foreach($familyGroup->members->where('role','member') as $membre)
                                            <div style="display:flex; align-items:center; gap:10px; padding:8px 10px; background:var(--bg-card); border-radius:8px;">
                                                <div style="width:32px; height:32px; border-radius:50%; background:var(--accent); display:flex; align-items:center; justify-content:center; font-size:0.8rem;  color:#fff; overflow:hidden; flex-shrink:0;">
                                                    @if($membre->user->avatar)
                                                        <img src="{{ Storage::url($membre->user->avatar) }}" style="width:100%; height:100%; object-fit:cover;">
                                                    @elseif($membre->user->avatar_url)
                                                        <img src="{{ $membre->user->avatar_url }}" style="width:100%; height:100%; object-fit:cover;">
                                                    @else
                                                        {{ strtoupper(substr($membre->user->name, 0, 1)) }}
                                                    @endif
                                                </div>
                                                <div style="flex:1;">
                                                    <div style="font-size:0.85rem;  color:var(--text-primary);">{{ $membre->user->name }}</div>
                                                    <div style="font-size:0.72rem; color:var(--text-muted);">{{ $membre->user->email }}</div>
                                                </div>
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--neon)" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                                            </div>
                                        @endforeach
                            </div>
                        @endif
                    </div>

                    <div style="margin-bottom:18px;">
                        <label>Permission</label>
                        <div style="display:flex; gap:16px; margin-top:8px;">
                            <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                <input type="radio" value="lecture" x-model="permission" style="width:18px; height:18px; accent-color:var(--neon);">
                                <span style="font-size:0.875rem; color:var(--text-primary);">Lecture</span>
                            </label>
                            <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
                                <input type="radio" value="ecriture" x-model="permission" style="width:18px; height:18px; accent-color:var(--neon);">
                                <span style="font-size:0.875rem; color:var(--text-primary);">Écriture</span>
                            </label>
                        </div>
                    </div>

                    <div style="background:var(--accent-dim); border:1px solid var(--border-bright); border-radius:9px; padding:10px 14px; margin-bottom:18px;">
                        <p style="font-size:0.78rem; color:var(--text-secondary); margin:0; line-height:1.5;">
                            Seule la clé de chaque élément choisi est chiffrée, dans ce navigateur, avec la clé publique du destinataire. Il ne reçoit jamais la clé de votre coffre ; le serveur ne voit aucune clé en clair.
                        </p>
                    </div>

                    <p x-show="destinataires.length" class="s-mono" style="font-size:0.72rem; color:var(--text-muted); margin-bottom:12px;">
                        Empreinte de la clé publique : <template x-for="d in destinataires" :key="d.id"><span x-text="d.email + ' · ' + d.empreinte + '  '"></span></template>
                    </p>
                    <p class="error-msg" role="alert" x-show="erreur" x-text="erreur" style="margin-bottom:12px;"></p>

                    <div style="display:flex; gap:8px; justify-content:flex-end;">
                        <button type="button" @click="showFormulaire = false" class="btn-secondary">Annuler</button>
                        <button type="submit" class="btn-primary" :disabled="busy">
                            <span x-text="busy ? 'Chiffrement…' : 'Envoyer l’invitation'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        @if($invitationsEnAttente->isNotEmpty())
            <div style="margin-bottom: 28px;">
                <h2 style="font-size: 1rem; color: var(--text-secondary); margin-bottom: 12px;">Invitations en attente ({{ $invitationsEnAttente->count() }})</h2>
                <div style="display: flex; flex-direction: column; gap: 8px;">
                    @foreach($invitationsEnAttente as $invitation)
                        <div class="card" style="border-color: rgb(var(--c-jaune) / 0.2); padding: 14px 16px;">
                            <div style="display: flex; align-items: center; gap: 12px;">
                                <div style="flex: 1; min-width: 0;">
                                    <div style="font-size: 0.875rem; color: var(--text-primary);">{{ count($invitation->element_ids ?? []) }} élément(s) · {{ $invitation->coffre?->nom }}</div>
                                    <div style="font-size: 0.78rem; color: var(--text-muted);">→ {{ $invitation->email_destinataire }} · {{ ucfirst($invitation->permission) }} · Expire {{ $invitation->expire_le->diffForHumans() }}</div>
                                </div>
                                <form method="POST" action="{{ route('partage.annuler', $invitation->id) }}">
                                    @csrf @method('PATCH')
                                    <button type="submit" class="btn-secondary" style="padding: 6px 12px; font-size: 0.78rem;">Annuler</button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <div style="margin-bottom: 28px;">
            <h2 style="font-size: 1rem; color: var(--text-secondary); margin-bottom: 12px;">Partagés par moi (<span x-text="envoyes.length"></span>)</h2>
            <template x-for="p in envoyes" :key="p.id">
                <div class="card" style="border-color: var(--border-bright); padding: 14px 16px; margin-bottom: 8px;">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <div style="flex: 1; min-width: 0;">
                            <div style="font-size: 0.875rem; color: var(--text-primary);" x-text="nomElement(p.element_id)"></div>
                            <div style="font-size: 0.78rem; color: var(--text-muted);" x-text="'→ ' + p.destinataire + ' · ' + (p.permission === 'ecriture' ? 'Écriture' : 'Lecture')"></div>
                        </div>
                        <button type="button" class="btn-danger" style="padding: 6px 12px; font-size: 0.78rem;" @click="revoquer(p)">Révoquer</button>
                    </div>
                </div>
            </template>
            @foreach($partagesEnvoyes->where('statut', 'accepte') as $share)
                <div class="card" style="border-color: var(--border-bright); padding: 14px 16px; margin-bottom: 8px;">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <div style="flex: 1; min-width: 0;">
                            <div style="font-size: 0.875rem; color: var(--text-primary);">Coffre « {{ $share->coffre->nom }} » (ancien partage)</div>
                            <div style="font-size: 0.78rem; color: var(--text-muted);">→ {{ $share->destinataire->name }} · {{ ucfirst($share->permission) }}</div>
                        </div>
                        <form method="POST" action="{{ route('partage.revoquer', $share->id) }}">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn-danger" style="padding: 6px 12px; font-size: 0.78rem;">Révoquer</button>
                        </form>
                    </div>
                </div>
            @endforeach
            <div x-show="envoyes.length === 0 && {{ $partagesEnvoyes->where('statut', 'accepte')->isEmpty() ? 'true' : 'false' }}" style="text-align: center; padding: 32px; background: var(--bg-surface); border: 1px dashed var(--border); border-radius: 12px;">
                <p style="color: var(--text-muted); font-size: 0.875rem;">Aucun élément partagé pour le moment.</p>
            </div>
        </div>

        <div>
            <h2 style="font-size: 1rem; color: var(--text-secondary); margin-bottom: 12px;">Partagés avec moi (<span x-text="recus.length + {{ $partagesRecus->count() }}"></span>)</h2>
            <template x-for="p in recus" :key="p.element_id">
                <a :href="'/services/' + p.element_id" class="card" style="display:block; text-decoration:none; border-color: var(--border-bright); padding: 14px 16px; margin-bottom: 8px;">
                    <div style="font-size: 0.875rem; color: var(--text-primary);" x-text="nomElement(p.element_id)"></div>
                    <div style="font-size: 0.78rem; color: var(--text-muted);" x-text="'Partagé par ' + p.proprietaire + ' · ' + (p.permission === 'ecriture' ? 'Écriture' : 'Lecture')"></div>
                </a>
            </template>
            @foreach($partagesRecus as $share)
                <div class="card" style="border-color: var(--border-bright); padding: 14px 16px; margin-bottom: 8px;">
                    <div style="font-size: 0.875rem; color: var(--text-primary);">{{ $share->coffre->nom }}</div>
                    <div style="font-size: 0.78rem; color: var(--text-muted);">Partagé par {{ $share->proprietaire->name }} · {{ ucfirst($share->permission) }}</div>
                </div>
            @endforeach
        </div>

    </div>

    <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        .s-pipeline { display: flex; align-items: center; gap: 14px; }
        .s-pipe-node { display: flex; flex-direction: column; align-items: center; gap: 10px; font-size: 0.68rem; color: var(--text-muted); text-align: center; flex-shrink: 0; }
        .s-node { width: 70px; height: 70px; border-radius: 18px; display: grid; place-items: center; background: var(--bg-surface); border: 1px solid var(--trait); color: var(--accent-ultra); }
        .s-node-1 { animation: s-lit 3.6s infinite; } .s-node-2 { animation: s-lit 3.6s 1.2s infinite; } .s-node-3 { animation: s-lit 3.6s 2.4s infinite; }
        @keyframes s-lit { 0%, 100% { box-shadow: none; border-color: var(--trait); } 10%, 30% { box-shadow: 0 0 34px rgb(var(--c-vert) / .5); border-color: var(--neon); color: var(--neon); } }
        .s-pipe { position: relative; flex: 1; min-width: 30px; height: 2px; background: linear-gradient(90deg, rgb(var(--c-bleu) / .15), rgb(var(--c-bleu) / .5), rgb(var(--c-bleu) / .15)); }
        .s-packet { position: absolute; top: -5px; width: 44px; height: 12px; border-radius: 6px; background: radial-gradient(closest-side, #fff, var(--neon) 40%, transparent); animation: s-packet 1.8s cubic-bezier(.6,0,.4,1) infinite; }
        @media (max-width: 560px) { .s-node { width: 52px; height: 52px; } .s-pipe-node .s-mono { display: none; } }
        .input-error { border-color: var(--danger) !important; }
        select.input option { background: var(--bg-elevated); color: var(--text-primary); }
        .share-element-choice { display:flex; align-items:center; gap:12px; min-height:52px; padding:8px 12px; background:var(--bg-card); border-radius:10px; border:1px solid var(--border); cursor:pointer; transition: box-shadow .2s, background .2s; }
        .share-element-choice:hover { border-color: var(--accent); }
        .share-element-choice:has(input:checked) { border-color:var(--accent); background: rgb(var(--c-accent) / .08); box-shadow: 0 0 16px rgb(var(--c-bleu) / .18); }
        .share-element-choice:focus-within { outline:2px solid var(--accent); outline-offset:2px; }
    </style>

@endsection
