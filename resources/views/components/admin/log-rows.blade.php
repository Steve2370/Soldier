{{-- Lignes du journal. $who : afficher la colonne du compte. --}}
@props(['logs', 'who' => true])
<div class="adm-scroll">
    <table class="adm-table">
        <thead><tr><th>Date</th>@if($who)<th>Compte</th>@endif<th>Action</th><th>Détail</th><th>Adresse IP</th><th>Appareil</th></tr></thead>
        <tbody>
        @forelse($logs as $log)
            @php($device = $log->user_agent ? \App\Services\Insights\Device::from($log->user_agent) : null)
            <tr>
                <td class="adm-nowrap">{{ \App\Services\Insights\Format::date($log->created_at, 'D MMM, HH:mm:ss') }}</td>
                @if($who)
                    <td>@if($log->user)<a href="{{ route('admin.users.show', $log->user_id) }}">{{ $log->user->name }}</a>@else<span class="adm-muted">{{ $log->user_id ? 'Compte supprimé' : 'Inconnu' }}</span>@endif</td>
                @endif
                <td><span class="adm-tag is-{{ \App\Services\Insights\LogCatalog::tone($log->action) }}">{{ \App\Services\Insights\LogCatalog::label($log->action) }}</span></td>
                <td>{{ $log->description }}</td>
                <td class="adm-nowrap">{{ $log->ip_address ?? '–' }}@if($log->metadata['pays'] ?? null) <span class="adm-muted" data-country="{{ $log->metadata['pays'] }}">{{ $log->metadata['pays'] }}</span>@endif</td>
                <td class="adm-nowrap">{{ $device ? $device['browser'].', '.$device['os'] : '–' }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="adm-empty">Aucune entrée.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
