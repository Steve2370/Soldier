@extends('layouts.admin')
@section('title', 'Fiche d’un compte, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <a href="{{ route('admin.users') }}" class="adm-back">← Utilisateurs</a>
    <x-admin.head :title="$user->name" :sub="$user->email">
        <div class="adm-tags">
            @if($user->is_admin)<span class="adm-tag is-attention">Admin</span>@endif
            @if($user->deleted_at)<span class="adm-tag is-mauvais">Supprimé le {{ Format::date($user->deleted_at, 'D MMM YYYY') }}</span>@endif
            <span class="adm-tag is-{{ $user->email_verified_at ? 'bon' : 'mauvais' }}">Courriel {{ $user->email_verified_at ? 'vérifié' : 'non vérifié' }}</span>
            <x-admin.plan :user="$user" />
        </div>
    </x-admin.head>

    <div class="adm-grid">
        <x-admin.tile label="Éléments" :value="Format::number($user->elements_count)" hint="contenu illisible pour nous" />
        <x-admin.tile label="Partages accordés" :value="Format::number($shares)" :compare="false" />
        <x-admin.tile label="Sessions ouvertes" :value="Format::number($sessions)" hint="sur le site" />
        <x-admin.tile label="Dernier passage" :value="Format::ago($user->last_seen_at)" :hint="$user->last_seen_at ? Format::date($user->last_seen_at) : 'depuis le début de la mesure'" />
    </div>

    <div class="adm-cols">
        <x-admin.panel title="Compte">
            <dl class="adm-facts">
                <div><dt>Numéro</dt><dd>{{ $user->id }}</dd></div>
                <div><dt>Inscrit le</dt><dd>{{ Format::date($user->created_at) }}</dd></div>
                <div><dt>Connexion par</dt><dd>{{ \App\Services\Insights\Metrics::originName($user->oauth_provider, 'Courriel et mot de passe') }}</dd></div>
                <div><dt>Coffre</dt><dd>{{ $user->has_vault ? 'Créé' : 'Pas encore créé' }}</dd></div>
                <div><dt>Authenticator</dt><dd>{{ $user->has_totp ? 'Activé' : 'Non' }}</dd></div>
                <div><dt>Code par courriel</dt><dd>{{ $user->has_email_mfa ? 'Activé' : 'Non' }}</dd></div>
                <div><dt>Passkeys</dt><dd>{{ $user->passkeys_count }}</dd></div>
                <div><dt>Extension Chrome</dt><dd>{{ $extension ? 'Vue '.Format::ago($extension) : 'Non utilisée' }}</dd></div>
                <div><dt>Famille</dt><dd>@if($group){{ $group->owner_id === $user->id ? 'Propriétaire' : 'Membre du groupe de '.($group->owner->name ?? 'un compte supprimé') }}, {{ $group->members_count }} / 6 @else Aucune @endif</dd></div>
            </dl>
        </x-admin.panel>

        <x-admin.panel title="Actions">
            @if($user->deleted_at)
                <p class="adm-empty">Compte supprimé par son titulaire. Il sera effacé 30 jours après sa suppression.</p>
            @else
                <div class="adm-steps">
                    @if($user->family_granted_at)
                        <details>
                            <summary>Retirer l’accès offert</summary>
                            <form method="POST" action="{{ route('admin.users.family-grant.destroy', $user) }}">
                                @csrf @method('DELETE')
                                <label class="adm-check"><input type="checkbox" name="confirmation" value="1" required> Confirmer. Un abonnement payé, s’il existe, est conservé. Sinon, les membres de la famille perdent leur accès.</label>
                                <button type="submit" class="btn-secondary">Retirer l’accès offert</button>
                            </form>
                        </details>
                    @else
                        <form method="POST" action="{{ route('admin.users.family-grant.store', $user) }}">
                            @csrf @method('PUT')
                            <button type="submit" class="btn-secondary">Offrir le forfait Famille</button>
                            <p>Sans facturation Stripe.</p>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('admin.users.sessions.fermer', $user) }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn-secondary">Fermer les sessions</button>
                        <p>Compte volé ou appareil perdu : déconnecte le site et l’extension partout.</p>
                    </form>
                    @if($user->id !== auth()->id())
                        <details class="is-danger">
                            <summary>Supprimer le compte</summary>
                            <form method="POST" action="{{ route('admin.users.supprimer', $user) }}">
                                @csrf @method('DELETE')
                                <p>Efface définitivement {{ $user->name }}, ses coffres et ses partages. Impossible à annuler, et sans effet sur les paiements.</p>
                                <label for="delete-email">Recopiez {{ $user->email }} pour confirmer :</label>
                                <input id="delete-email" name="confirmation_email" type="email" required autocomplete="off" class="input">
                                <div class="adm-actions"><button type="button" class="btn-secondary" data-close-details>Annuler</button><button type="submit" class="btn-danger">Supprimer définitivement</button></div>
                            </form>
                        </details>
                    @else
                        <p>Votre propre compte ne peut pas être supprimé ici.</p>
                    @endif
                </div>
            @endif
        </x-admin.panel>

        <x-admin.panel title="Adresses IP" note="90 derniers jours">
            <ul class="adm-list">
                @forelse($ips as $ip)
                    <li>
                        <span>{{ $ip->ip }} @if($ip->country)<small data-country="{{ $ip->country }}">{{ $ip->country }}</small>@endif<br>
                            <small>{{ $ip->events }} événement(s), {{ Format::ago($ip->last_at) }}@if($others->has($ip->ip)). Aussi vue avec : @foreach($others[$ip->ip]->take(5) as $o)<a href="{{ route('admin.users.show', $o->id) }}">{{ $o->name }}</a>{{ $loop->last ? '' : ', ' }}@endforeach @endif</small></span>
                        @if($ip->failures)<span class="adm-tag is-mauvais">{{ $ip->failures }} refus</span>@endif
                    </li>
                @empty
                    <li class="adm-empty">Aucune adresse enregistrée.</li>
                @endforelse
            </ul>
        </x-admin.panel>

        <x-admin.panel title="Appareils" note="90 derniers jours">
            <ul class="adm-list">
                @forelse($devices as $d)
                    <li><span>{{ $d['browser'] }} sur {{ $d['os'] }}<br><small>{{ ucfirst($d['device']) }}, {{ $d['events'] }} événement(s)</small></span><span>{{ Format::ago($d['last_at']) }}</span></li>
                @empty
                    <li class="adm-empty">Aucun appareil enregistré.</li>
                @endforelse
            </ul>
        </x-admin.panel>
    </div>

    @if($payments->isNotEmpty())
        <x-admin.panel title="Paiements">
            <ul class="adm-list">
                @foreach($payments as $payment)
                    <li><span>{{ Format::date($payment->occurred_at) }}</span><span>{{ Format::money($payment->amount, $payment->currency) }} <span class="adm-tag is-{{ ['paid' => 'bon', 'failed' => 'mauvais'][$payment->status] ?? 'neutre' }}">{{ ['paid' => 'Payé', 'failed' => 'Échoué', 'refunded' => 'Remboursé'][$payment->status] }}</span></span></li>
                @endforeach
            </ul>
        </x-admin.panel>
    @endif

    <x-admin.panel title="Activité" flush>
        <x-slot:action><a href="{{ route('admin.logs', ['user_id' => $user->id]) }}">Tout le journal →</a></x-slot:action>
        <x-admin.log-rows :logs="$logs" :who="false" />
    </x-admin.panel>
@endsection
