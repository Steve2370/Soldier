{{--
    Courbe interactive dessinée par resources/js/admin/chart.ts.
    $series : [['label' => …, 'points' => [['key' => date, 'value' => n]], 'tone' => 'a' ou 'b', 'group' => nom], …]
    Un « group » différent par courbe affiche un menu pour choisir laquelle regarder.
--}}
@props(['series', 'title', 'money' => null])
@php($groups = collect($series)->pluck('group')->filter()->unique()->values())
<div class="adm-chart" data-chart="{{ json_encode(['series' => $series, 'money' => $money]) }}">
    <div class="adm-chart-tools">
        @if($groups->count() > 1)
            <label class="s-sr" for="{{ $id = 'g'.\Illuminate\Support\Str::random(6) }}">Indicateur affiché</label>
            <select id="{{ $id }}" class="input" data-chart-select>
                @foreach($groups as $group)<option>{{ $group }}</option>@endforeach
            </select>
        @elseif(count($series) > 1)
            <ul class="adm-legend">@foreach($series as $s)<li class="tone-{{ $s['tone'] ?? 'a' }}">{{ $s['label'] }}</li>@endforeach</ul>
        @endif
    </div>
    <div class="adm-plot" data-chart-plot tabindex="0" role="img" aria-label="{{ $title }}. Les valeurs sont dans le tableau qui suit."></div>
    <details class="adm-data">
        <summary>Voir les valeurs</summary>
        <div class="adm-scroll" data-chart-table></div>
    </details>
</div>
