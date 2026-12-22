@extends('layouts.admin')
@section('title', 'En direct, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="En direct" sub="Les 30 dernières minutes. La page se met à jour toutes les 15 secondes tant que vous l’utilisez." />
    <div data-live>
        <div class="adm-grid">
            <x-admin.tile label="Visiteurs" :value="Format::number($live['visiteurs'])" hint="ces 5 dernières minutes" />
            <x-admin.tile label="Comptes connectés" :value="Format::number($live['comptes'])" hint="ces 5 dernières minutes" />
            <x-admin.tile label="Pages vues" :value="Format::number(array_sum(array_column($perMinute, 'value')))" hint="ces 30 dernières minutes" :series="$perMinute" />
        </div>
        <div class="adm-cols">
            <x-admin.panel title="Pages ouvertes" note="5 dernières minutes"><x-admin.bars :rows="$pages" empty="Personne en ce moment." /></x-admin.panel>
            <x-admin.panel title="Comptes vus" note="15 dernières minutes">
                <ul class="adm-list">
                    @forelse($accounts as $account)
                        <li><a href="{{ route('admin.users.show', $account->id) }}">{{ $account->name }}</a><span>{{ Format::ago($account->last_seen_at) }}</span></li>
                    @empty
                        <li class="adm-empty">Aucun compte connecté.</li>
                    @endforelse
                </ul>
            </x-admin.panel>
        </div>
        <x-admin.panel title="Derniers événements" flush><x-admin.log-rows :logs="$logs" /></x-admin.panel>
    </div>
@endsection
