{{-- Barres horizontales classées. $share : afficher aussi la part du total. $of : la barre pleine vaut ce nombre (entonnoir). --}}
@props(['rows', 'share' => true, 'of' => null, 'empty' => 'Rien sur cette période.'])
@php
    $total = $of ?? array_sum(array_column($rows, 'value'));
    $max = $of ?? max([1, ...array_column($rows, 'value')]);
@endphp
@if($total > 0)
    <ul class="adm-bars">
        @foreach($rows as $row)
            <li>
                <span class="adm-bar" style="width: {{ round($row['value'] / max(1, $max) * 100, 2) }}%"></span>
                <span class="adm-bar-label" @if($row['country'] ?? null) data-country="{{ $row['country'] }}" @endif>{{ $row['label'] }}</span>
                <b>{{ \App\Services\Insights\Format::number($row['value']) }}</b>
                @if($share)<i>{{ \App\Services\Insights\Format::percent($row['value'] / max(1, $total)) }}</i>@endif
            </li>
        @endforeach
    </ul>
@else
    <p class="adm-empty">{{ $empty }}</p>
@endif
