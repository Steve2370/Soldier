@php
    $groups = [
        'Analyse' => [
            ['admin.index', 'Vue d’ensemble', '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>'],
            ['admin.live', 'En direct', '<circle cx="12" cy="12" r="2"/><path d="M7.8 16.2a6 6 0 0 1 0-8.4M16.2 7.8a6 6 0 0 1 0 8.4M4.9 19.1a10 10 0 0 1 0-14.2M19.1 4.9a10 10 0 0 1 0 14.2"/>'],
            ['admin.audience', 'Audience', '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-7 7-7s7 3 7 7"/><path d="M16 4a4 4 0 0 1 0 8M22 21c0-3-2-5.5-5-6.5"/>'],
            ['admin.vaults', 'Coffres et partages', '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>'],
            ['admin.finances', 'Finances', '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>'],
            ['admin.export', 'Exporter', '<path d="M12 3v12M7 10l5 5 5-5M4 21h16"/>'],
        ],
        'Sécurité' => [
            ['admin.logins', 'Connexions', '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m11 12 9-9M16 7l3 3"/>'],
            ['admin.logs', 'Journal', '<path d="M4 6h16M4 12h16M4 18h10"/>'],
        ],
        'Gestion' => [
            ['admin.users', 'Utilisateurs', '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/>'],
            ['admin.families', 'Familles', '<path d="M3 11 12 4l9 7M5 10v10h14V10"/><path d="M10 20v-5h4v5"/>'],
            ['admin.emails', 'Courriels', '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>'],
        ],
    ];
@endphp
<a href="{{ route('dashboard') }}" class="nav-item">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>
    Retour au coffre
</a>
@foreach($groups as $title => $items)
    <div class="nav-section-label">{{ $title }}</div>
    @foreach($items as [$name, $label, $icon])
        @php($current = request()->routeIs($name, $name === 'admin.users' ? 'admin.users.*' : $name))
        <a href="{{ route($name) }}" class="nav-item {{ $current ? 'active' : '' }}" @if($current) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icon !!}</svg>
            {{ $label }}
        </a>
    @endforeach
@endforeach
