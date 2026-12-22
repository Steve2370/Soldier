@extends('layouts.admin')
@section('title', 'Coffres et partages, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Coffres et partages" sub="Des nombres seulement. Les noms, les adresses et le contenu des coffres ne sont jamais affichés ici." :period="$period" />
    <div class="adm-grid">
        <x-admin.tile label="Éléments chiffrés" :value="Format::number($vaults['elements'])" :hint="'dans '.Format::number($vaults['coffres']).' coffres'" />
        <x-admin.tile label="Par compte" :value="Format::number($vaults['par_compte'], 1)" hint="éléments en moyenne" />
        <x-admin.tile label="Format zero-knowledge" :value="Format::percent($vaults['v2'])" hint="des éléments, le reste au prochain déverrouillage" />
        <x-admin.tile label="Dans la corbeille" :value="Format::number($vaults['corbeille'])" hint="effacés après 30 jours" />
        <x-admin.tile label="Éléments partagés" :value="Format::number($sharing['elements'])" hint="partages en cours" />
        <x-admin.tile label="Coffres partagés" :value="Format::number($sharing['coffres'])" hint="hors Famille" />
        <x-admin.tile label="Invitations en attente" :value="Format::number($sharing['en_attente'])" hint="encore valables" />
    </div>
    <x-admin.panel title="Évolution">
        <x-admin.chart title="Éléments ajoutés et partages envoyés" :series="[['label' => 'Éléments ajoutés', 'group' => 'Éléments ajoutés', 'points' => $series['elements']], ['label' => 'Partages envoyés', 'group' => 'Partages envoyés', 'points' => $series['partages']]]" />
    </x-admin.panel>
    <div class="adm-cols">
        <x-admin.panel title="Types d’éléments" note="Aujourd’hui"><x-admin.bars :rows="$types" empty="Aucun élément." /></x-admin.panel>
        <x-admin.panel title="Taille des coffres" note="Comptes, selon leur nombre d’éléments"><x-admin.bars :rows="$sizes" /></x-admin.panel>
        <x-admin.panel title="Gestes dans les coffres" note="Sur la période, 90 jours au plus"><x-admin.bars :rows="$actions" :share="false" /></x-admin.panel>
        <x-admin.panel title="Invitations de partage" note="Envoyées sur la période"><x-admin.bars :rows="$invitations" /></x-admin.panel>
    </div>
@endsection
