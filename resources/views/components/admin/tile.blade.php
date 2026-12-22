{{-- Un indicateur. $change vient de Format::change ; $good : 1 si monter est bon, -1 si c'est mauvais, 0 si neutre. --}}
@props(['label', 'value', 'change' => null, 'compare' => true, 'good' => 1, 'series' => null, 'hint' => null])
@php
    $points = array_column($series ?? [], 'value');
    $max = max([1, ...$points]);
    $line = collect($points)->map(fn ($v, $i) => round($i * 100 / max(1, count($points) - 1), 2).','.round(23 - $v / $max * 21, 2))->implode(' ');
    $tone = $change ? $change['direction'] * $good : 0;
@endphp
<div class="adm-tile">
    <p class="adm-label">{{ $label }}</p>
    <p class="adm-value">{{ $value }}</p>
    @if($change)
        <p class="adm-change {{ $tone > 0 ? 'is-good' : ($tone < 0 ? 'is-bad' : '') }}"><b>{{ ['↘', '→', '↗'][$change['direction'] + 1] }} {{ $change['text'] }}</b> vs période précédente</p>
    @elseif($hint)
        <p class="adm-change">{{ $hint }}</p>
    @elseif($compare)
        <p class="adm-change">Pas de comparaison possible</p>
    @endif
    @if(count($points) > 1)
        <svg class="adm-spark" viewBox="0 0 100 24" preserveAspectRatio="none" aria-hidden="true"><polyline points="{{ $line }}"/></svg>
    @endif
</div>
