@extends('layouts.admin')
@section('title', 'Utilisateurs, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Utilisateurs" :sub="Format::number($users->total()).' compte(s)'.($search !== '' || $filter !== '' ? ' pour cette recherche' : '')">
        <form method="GET" class="adm-search" role="search">
            <label class="s-sr" for="u-q">Nom ou courriel</label>
            <input id="u-q" type="search" name="q" value="{{ $search }}" placeholder="Nom ou courriel" class="input">
            @if($filter !== '')<input type="hidden" name="filtre" value="{{ $filter }}">@endif
            <button type="submit" class="btn-primary">Chercher</button>
        </form>
    </x-admin.head>
    <nav class="adm-pills" aria-label="Filtrer les comptes">
        @foreach($filters as $key => $label)
            <a href="{{ route('admin.users', array_filter(['filtre' => $key, 'q' => $search])) }}" @if($key === $filter) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <x-admin.panel flush>
        <div class="adm-scroll">
            <table class="adm-table adm-stack">
                <thead><tr><th>Compte</th><th>Forfait</th><th>Second facteur</th><th>Éléments</th><th>Inscription</th><th>Dernier passage</th></tr></thead>
                <tbody>
                @forelse($users as $u)
                    <tr>
                        <td><a href="{{ route('admin.users.show', $u) }}"><b>{{ $u->name }}</b></a> @if($u->is_admin)<span class="adm-tag is-attention">Admin</span>@endif<br><small>{{ $u->email }}</small>@unless($u->email_verified_at) <span class="adm-tag">Non vérifié</span>@endunless</td>
                        <td data-label="Forfait"><x-admin.plan :user="$u" /></td>
                        <td data-label="Second facteur">{{ collect(['Authenticator' => $u->has_totp, 'Courriel' => $u->has_email_mfa, 'Passkey' => $u->passkeys_count])->filter()->keys()->implode(', ') ?: 'Aucun' }}</td>
                        <td data-label="Éléments">{{ Format::number($u->elements_count) }}</td>
                        <td data-label="Inscription" class="adm-nowrap">{{ Format::date($u->created_at, 'D MMM YYYY') }}</td>
                        <td data-label="Dernier passage" class="adm-nowrap">{{ Format::ago($u->last_seen_at) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="adm-empty">Aucun compte trouvé.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-admin.pages :of="$users" />
    </x-admin.panel>
@endsection
