@extends('layouts.admin')
@section('title', 'Vue d’ensemble, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Vue d’ensemble" sub="Trafic, comptes, coffres et sécurité, comparés à la période précédente de même durée." :period="$period" />

    <div class="adm-grid adm-hero">
        <x-admin.tile label="Visiteurs" :value="Format::number($now['visiteurs'])" :change="Format::change($now['visiteurs'], $before['visiteurs'])" :series="$series['visiteurs']" />
        <div class="adm-tile">
            <p class="adm-label"><span class="s-dot" aria-hidden="true"></span> En ce moment</p>
            <p class="adm-value">{{ Format::number($live['visiteurs']) }}</p>
            <p class="adm-change">visiteur(s), dont {{ $live['comptes'] }} compte(s) connecté(s), en 5 minutes</p>
            <a href="{{ route('admin.live') }}">Voir en direct →</a>
        </div>
        <div class="adm-tile">
            <p class="adm-label">Depuis le début</p>
            <dl class="adm-facts">
                <div><dt>Comptes</dt><dd>{{ Format::number($totals['comptes']) }}</dd></div>
                <div><dt>Éléments chiffrés</dt><dd>{{ Format::number($totals['elements']) }}</dd></div>
                <div><dt>Abonnés payants</dt><dd>{{ Format::number($totals['payants']) }}</dd></div>
                <div><dt>Familles</dt><dd>{{ Format::number($totals['familles']) }}</dd></div>
            </dl>
        </div>
    </div>

    <x-admin.panel title="À surveiller" note="Toutes périodes confondues">
        <div class="adm-watch">
            @foreach([
                ['ip_suspectes', 'IP suspectes (24 h)', route('admin.logins', ['periode' => '24h'])],
                ['admins_sans_mfa', 'Admins sans Authenticator', route('admin.users', ['filtre' => 'admin'])],
                ['paiements_en_retard', 'Abonnements impayés', route('admin.finances')],
                ['abonnements_orphelins', 'Abonnements de comptes supprimés', route('admin.finances')],
                ['coffres_a_renouveler', 'Clés Famille à renouveler', route('admin.families')],
                ['elements_anciens', 'Éléments à rechiffrer (ancien format)', route('admin.vaults')],
            ] as [$key, $label, $url])
                <a href="{{ $url }}" class="{{ $watch[$key] ? 'is-alert' : '' }}"><span>{{ $label }}</span><b>{{ Format::number($watch[$key]) }}</b></a>
            @endforeach
        </div>
    </x-admin.panel>

    <x-admin.panel title="Évolution">
        <x-admin.chart title="Évolution sur la période" :series="collect(['visiteurs' => 'Visiteurs', 'pages_vues' => 'Pages vues', 'inscriptions' => 'Inscriptions', 'actifs' => 'Comptes actifs', 'connexions' => 'Connexions', 'refus' => 'Connexions refusées', 'elements' => 'Éléments ajoutés'])->map(fn ($label, $key) => ['label' => $label, 'group' => $label, 'points' => $series[$key]])->values()->all()" />
    </x-admin.panel>

    <div class="adm-grid">
        <x-admin.tile label="Visites" :value="Format::number($now['visites'])" :change="Format::change($now['visites'], $before['visites'])" />
        <x-admin.tile label="Pages vues" :value="Format::number($now['pages_vues'])" :change="Format::change($now['pages_vues'], $before['pages_vues'])" :series="$series['pages_vues']" />
        <x-admin.tile label="Durée d’une visite" :value="Format::duration($now['duree'])" :change="Format::change($now['duree'], $before['duree'])" />
        <x-admin.tile label="Taux de rebond" :value="Format::percent($now['rebond'])" :change="Format::change($now['rebond'], $before['rebond'], true)" :good="-1" />
        <x-admin.tile label="Inscriptions" :value="Format::number($now['inscriptions'])" :change="Format::change($now['inscriptions'], $before['inscriptions'])" :series="$series['inscriptions']" />
        <x-admin.tile label="Comptes actifs" :value="Format::number($now['actifs'])" :change="Format::change($now['actifs'], $before['actifs'])" :series="$series['actifs']" />
        <x-admin.tile label="Connexions" :value="Format::number($now['connexions'])" :change="Format::change($now['connexions'], $before['connexions'])" :series="$series['connexions']" />
        <x-admin.tile label="Connexions refusées" :value="Format::number($now['refus'])" :change="Format::change($now['refus'], $before['refus'])" :good="-1" :series="$series['refus']" />
        <x-admin.tile label="Éléments ajoutés" :value="Format::number($now['elements'])" :change="Format::change($now['elements'], $before['elements'])" :series="$series['elements']" />
        <x-admin.tile label="Partages envoyés" :value="Format::number($now['partages'])" :change="Format::change($now['partages'], $before['partages'])" />
        <x-admin.tile label="Nouveaux abonnements" :value="Format::number($now['abonnements'])" :change="Format::change($now['abonnements'], $before['abonnements'])" />
    </div>
    @if($now['connexions'] === null || $before['connexions'] === null)
        <p class="adm-note">Le journal garde 90 jours : les connexions et les comptes actifs ne remontent pas plus loin, et la courbe est vide avant.</p>
    @endif

    <div class="adm-cols">
        <x-admin.panel title="Pages les plus vues" note="Pages vues"><x-admin.bars :rows="$pages" /></x-admin.panel>
        <x-admin.panel title="Provenance" note="Visites"><x-admin.bars :rows="$sources" /></x-admin.panel>
        <x-admin.panel title="Pays" note="Visites">
            <x-admin.bars :rows="array_map(fn ($r) => ['label' => $r['label'] ?? 'Inconnu', 'country' => strlen((string) $r['label']) === 2 ? $r['label'] : null, 'value' => $r['value']], $countries)" />
            @unless($geoip)
                <p class="adm-note">Base de pays non installée. Sur le serveur : <code>php artisan soldier:mettre-a-jour-pays</code></p>
            @endunless
        </x-admin.panel>
        <x-admin.panel title="Appareils et navigateurs" note="Visites"><x-admin.bars :rows="$devices" /><hr class="adm-rule"><x-admin.bars :rows="$browsers" /></x-admin.panel>
    </div>
    <p class="adm-note">Mesure anonyme : sans cookie, sans adresse IP enregistrée. Les robots, les admins et les navigateurs qui demandent à ne pas être suivis ne sont pas comptés.@if($geoip) Pays : <a href="https://db-ip.com" rel="noopener noreferrer">IP Geolocation by DB-IP</a>.@endif</p>
@endsection
