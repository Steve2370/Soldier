@extends('layouts.admin')
@section('title', 'Finances, administration')
@use('App\Services\Insights\Format')

@php($states = ['active' => ['Actif', 'bon'], 'trialing' => ['Essai', 'bon'], 'past_due' => ['En retard', 'mauvais'], 'unpaid' => ['Impayé', 'mauvais'], 'incomplete' => ['Paiement à finir', 'mauvais'], 'canceled' => ['Terminé', 'neutre'], 'incomplete_expired' => ['Jamais payé', 'neutre'], 'paused' => ['En pause', 'neutre']])

@section('admin')
    <x-admin.head title="Finances" sub="Forfait Famille : abonnés, encaissements et départs." :period="$period" />
    <div class="adm-grid">
        <x-admin.tile label="Revenu mensuel estimé" :value="Format::money($plans['mensuel'])" :hint="'abonnements actifs × '.Format::money(config('insights.family_price_cents'))" />
        <x-admin.tile label="Abonnés payants" :value="Format::number($plans['payants'])" :hint="Format::percent($plans['conversion'], 1).' des comptes vérifiés'" />
        <x-admin.tile label="Nouveaux abonnements" :value="Format::number($flow['nouveaux'])" :change="Format::change($flow['nouveaux'], $flowBefore['nouveaux'])" />
        <x-admin.tile label="Abonnements terminés" :value="Format::number($flow['termines'])" :change="Format::change($flow['termines'], $flowBefore['termines'])" :good="-1" />
        <x-admin.tile label="Départs prévus" :value="Format::number($plans['fin_prevue'])" hint="résiliés, encore actifs jusqu’à l’échéance" />
        <x-admin.tile label="Impayés" :value="Format::number($plans['en_retard'])" hint="paiement en retard ou à finir" />
        <x-admin.tile label="Forfaits offerts" :value="Format::number($plans['offerts'])" hint="sans facturation" />
    </div>
    @foreach($currencies as $currency)
        @php($m = $money[$currency] ?? ['paid' => 0, 'payments' => 0, 'refunded' => 0, 'failed' => 0])
        @php($b = $moneyBefore[$currency] ?? ['paid' => 0, 'payments' => 0, 'refunded' => 0, 'failed' => 0])
        <x-admin.panel :title="'Encaissé en '.strtoupper($currency)" note="Avant les frais de Stripe">
            <div class="adm-grid adm-inner">
                <x-admin.tile label="Encaissé" :value="Format::money($m['paid'], $currency)" :change="Format::change($m['paid'], $b['paid'])" />
                <x-admin.tile label="Paiements réussis" :value="Format::number($m['payments'])" :change="Format::change($m['payments'], $b['payments'])" />
                <x-admin.tile label="Remboursé" :value="Format::money($m['refunded'], $currency)" :change="Format::change($m['refunded'], $b['refunded'])" :good="-1" />
                <x-admin.tile label="Paiements échoués" :value="Format::number($m['failed'])" :change="Format::change($m['failed'], $b['failed'])" :good="-1" />
            </div>
            @isset($series[$currency])
                <x-admin.chart :title="'Encaissements en '.strtoupper($currency)" :money="strtoupper($currency)" :series="[['label' => 'Encaissé', 'points' => $series[$currency]]]" />
            @endisset
        </x-admin.panel>
    @endforeach
    @if(! $series)
        <p class="adm-note">Aucun paiement enregistré. Les nouveaux paiements arrivent tout seuls par Stripe ; pour reprendre les anciens, sur le serveur : <code>php artisan soldier:importer-paiements</code></p>
    @endif
    <div class="adm-cols">
        <x-admin.panel title="Derniers paiements">
            <ul class="adm-list">
                @forelse($payments as $payment)
                    <li>
                        <span>@if($payment->user)<a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user->name }}</a>@else Compte supprimé @endif<br><small>{{ Format::date($payment->occurred_at) }}</small></span>
                        <span>{{ Format::money($payment->amount, $payment->currency) }} <span class="adm-tag is-{{ ['paid' => 'bon', 'failed' => 'mauvais'][$payment->status] ?? 'neutre' }}">{{ ['paid' => 'Payé', 'failed' => 'Échoué', 'refunded' => 'Remboursé'][$payment->status] }}</span></span>
                    </li>
                @empty
                    <li class="adm-empty">Aucun paiement.</li>
                @endforelse
            </ul>
        </x-admin.panel>
        <x-admin.panel title="Derniers abonnements">
            <ul class="adm-list">
                @forelse($subscriptions as $sub)
                    <li>
                        <span><a href="{{ route('admin.users.show', $sub->id) }}">{{ $sub->name }}</a><br><small>Depuis le {{ Format::date($sub->created_at, 'D MMM YYYY') }}@if($sub->ends_at), fin le {{ Format::date($sub->ends_at, 'D MMM YYYY') }}@endif</small></span>
                        <span>@if($sub->deleted_at)<span class="adm-tag is-mauvais">Compte supprimé</span> @endif<span class="adm-tag is-{{ $states[$sub->stripe_status][1] ?? 'neutre' }}">{{ $states[$sub->stripe_status][0] ?? $sub->stripe_status }}</span></span>
                    </li>
                @empty
                    <li class="adm-empty">Aucun abonnement.</li>
                @endforelse
            </ul>
        </x-admin.panel>
    </div>
@endsection
