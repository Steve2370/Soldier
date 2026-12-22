@extends('layouts.admin')
@section('title', 'Exporter, administration')

@section('admin')
    <x-admin.head title="Exporter les données" sub="Un fichier Excel prêt pour l’analyse : une feuille par sujet, de vraies dates et de vrais nombres." />
    <form method="GET" action="{{ route('admin.export.excel') }}" class="adm-panel adm-form">
        <fieldset>
            <legend>Période</legend>
            @foreach(\App\Services\Insights\SpreadsheetExport::PERIODS as $key => $label)
                <label class="adm-check"><input type="radio" name="periode" value="{{ $key }}" @checked($key === '30j')> {{ $label }}</label>
            @endforeach
        </fieldset>
        <label class="adm-check"><input type="checkbox" name="identites" value="1"> Inclure les noms et les courriels. Le fichier devient confidentiel ; sans cette case, chaque compte est un simple numéro.</label>
        <div><button type="submit" class="btn-primary">Télécharger (.xlsx)</button></div>
    </form>
    <x-admin.panel title="Contenu du fichier">
        <dl class="adm-facts adm-facts-long">
            @foreach(['Par jour' => 'Visiteurs, inscriptions, comptes actifs, connexions, éléments et partages, un jour par ligne.', 'Comptes' => 'Inscription, origine, second facteur, nombre d’éléments, forfait et dernier passage.', 'Familles' => 'Propriétaire, nombre de personnes et date de création.', 'Abonnements' => 'État, début et fin de chaque abonnement.', 'Paiements' => 'Chaque paiement, échec ou remboursement de la période.', 'Pages vues' => 'Chaque page vue, de façon anonyme.', 'Connexions' => 'Chaque connexion réussie ou refusée, sans adresse IP.'] as $sheet => $text)
                <div><dt>{{ $sheet }}</dt><dd>{{ $text }}</dd></div>
            @endforeach
        </dl>
        <p class="adm-note">Aucun nom, adresse web ou contenu d’élément n’est exporté.</p>
    </x-admin.panel>
@endsection
