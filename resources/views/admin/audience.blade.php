@extends('layouts.admin')
@section('title', 'Audience, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Audience" sub="Qui utilise Soldier, à quelle fréquence, et jusqu’où vont les nouveaux comptes." />
    <div class="adm-grid">
        <x-admin.tile label="Actifs aujourd’hui" :value="Format::number($active['jour'])" hint="24 dernières heures" />
        <x-admin.tile label="Actifs cette semaine" :value="Format::number($active['semaine'])" hint="7 derniers jours" />
        <x-admin.tile label="Actifs ce mois-ci" :value="Format::number($active['mois'])" hint="30 derniers jours" />
        <x-admin.tile label="Fidélité" :value="Format::percent($active['fidelite'])" hint="actifs du jour / actifs du mois" />
        <x-admin.tile label="Extension Chrome" :value="Format::number($extension)" hint="comptes, 30 derniers jours" />
    </div>
    <x-admin.panel title="30 derniers jours">
        <x-admin.chart title="Comptes actifs et inscriptions par jour" :series="[['label' => 'Comptes actifs', 'group' => 'Comptes actifs', 'points' => $series['actifs']], ['label' => 'Inscriptions', 'group' => 'Inscriptions', 'points' => $series['inscriptions']]]" />
    </x-admin.panel>
    <div class="adm-cols">
        <x-admin.panel title="Du compte au coffre utilisé" note="Part de tous les comptes"><x-admin.bars :rows="$funnel" :of="$funnel[0]['value']" /></x-admin.panel>
        <x-admin.panel title="Protection des comptes" note="Part de tous les comptes"><x-admin.bars :rows="$protections" :of="$funnel[0]['value']" /></x-admin.panel>
    </div>
    <x-admin.panel title="Rétention" note="Part des inscrits encore actifs, semaine après semaine">
        @if($cohorts)
            <div class="adm-scroll">
                <table class="adm-table adm-cohorts">
                    <thead><tr><th>Semaine du</th><th>Inscrits</th>@for($i = 1; $i <= 7; $i++)<th>S+{{ $i }}</th>@endfor</tr></thead>
                    <tbody>
                    @foreach($cohorts as $row)
                        <tr>
                            <td class="adm-nowrap">{{ $row['week']->locale('fr')->isoFormat('D MMMM') }}</td><td>{{ $row['signups'] }}</td>
                            @for($i = 0; $i < 7; $i++)
                                <td>@isset($row['rates'][$i])<span class="adm-heat" style="--v: {{ round($row['rates'][$i], 2) }}">{{ Format::percent($row['rates'][$i]) }}</span>@endisset</td>
                            @endfor
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="adm-empty">Aucune inscription ces 8 dernières semaines.</p>
        @endif
    </x-admin.panel>
    <div class="adm-cols">
        <x-admin.panel title="Heures de pointe" note="Pages vues, 30 jours, heure de Toronto">
            @php($peak = max(1, ...array_map('max', $heatmap)))
            <div class="adm-scroll">
                <table class="adm-hours">
                    <thead><tr><th><span class="s-sr">Jour</span></th>@for($h = 0; $h < 24; $h++)<th>{{ $h % 6 === 0 ? $h.' h' : '' }}</th>@endfor</tr></thead>
                    <tbody>
                    @foreach(['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'] as $d => $day)
                        <tr><th>{{ $day }}</th>@foreach($heatmap[$d] as $h => $n)<td title="{{ $day }} {{ $h }} h : {{ $n }} page(s)" style="--v: {{ round($n / $peak, 2) }}"><span class="s-sr">{{ $n }}</span></td>@endforeach</tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </x-admin.panel>
        <x-admin.panel title="Origine des comptes"><x-admin.bars :rows="$origins" /></x-admin.panel>
    </div>
@endsection
