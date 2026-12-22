@extends('layouts.admin')
@section('title', 'Connexions, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Connexions" sub="Qui entre, qui est refusé, et d’où viennent les essais répétés." :period="$period" />
    @unless($complete)
        <p class="adm-note">Le journal garde 90 jours : les chiffres ci-dessous s’arrêtent là.</p>
    @endunless
    <div class="adm-grid">
        <x-admin.tile label="Réussies" :value="Format::number($now['reussies'])" :change="Format::change($now['reussies'], $before['reussies'] ?? null)" />
        <x-admin.tile label="Refusées" :value="Format::number($now['refusees'])" :change="Format::change($now['refusees'], $before['refusees'] ?? null)" :good="-1" />
        <x-admin.tile label="Taux de refus" :value="Format::percent($now['taux'], 1)" :change="Format::change($now['taux'], $before['taux'] ?? null, true)" :good="-1" />
        <x-admin.tile label="Comptes connectés" :value="Format::number($now['comptes'])" :change="Format::change($now['comptes'], $before['comptes'] ?? null)" />
        <x-admin.tile label="Limites atteintes" :value="Format::number($now['limites'])" :change="Format::change($now['limites'], $before['limites'] ?? null)" :good="-1" />
    </div>
    <x-admin.panel title="Réussies et refusées">
        <x-admin.chart title="Connexions réussies et refusées" :series="[['label' => 'Réussies', 'tone' => 'a', 'points' => $series['connexions']], ['label' => 'Refusées', 'tone' => 'b', 'points' => $series['refus']]]" />
    </x-admin.panel>
    <x-admin.panel title="Adresses IP suspectes" :note="\App\Services\Insights\Metrics::SUSPICIOUS_FAILURES.' refus ou plus sur la période'" flush>
        <div class="adm-scroll">
            <table class="adm-table">
                <thead><tr><th>Adresse IP</th><th>Pays</th><th>Refus</th><th>Comptes visés</th><th>Réussites</th><th>Dernier refus</th><th></th></tr></thead>
                <tbody>
                @forelse($suspects as $ip)
                    <tr>
                        <td class="adm-nowrap">{{ $ip->ip }}</td>
                        <td>@if($ip->country)<span data-country="{{ $ip->country }}">{{ $ip->country }}</span>@else Inconnu @endif</td>
                        <td><b>{{ $ip->failures }}</b></td><td>{{ $ip->targets }}</td>
                        <td>@if($ip->successes)<span class="adm-tag is-attention">{{ $ip->successes }} à vérifier</span>@else 0 @endif</td>
                        <td class="adm-nowrap">{{ Format::ago($ip->last_at) }}</td>
                        <td><a href="{{ route('admin.logs', ['q' => $ip->ip]) }}">Journal →</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="adm-empty">Aucune adresse suspecte.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </x-admin.panel>
    <div class="adm-cols">
        <x-admin.panel title="Moyens de connexion"><x-admin.bars :rows="$methods" /></x-admin.panel>
        <x-admin.panel title="Raisons des refus"><x-admin.bars :rows="$reasons" empty="Aucun refus." /></x-admin.panel>
    </div>
    <x-admin.panel title="Détail" flush><x-admin.log-rows :logs="$logs" /><x-admin.pages :of="$logs" /></x-admin.panel>
@endsection
