@extends('layouts.admin')
@section('title', 'Familles, administration')
@use('App\Services\Insights\Format')

@section('admin')
    <x-admin.head title="Familles" :sub="Format::number($groups->total()).' groupe(s), 6 personnes au plus par groupe.'" />
    <x-admin.panel flush>
        <div class="adm-scroll">
            <table class="adm-table adm-stack">
                <thead><tr><th>Groupe</th><th>Propriétaire</th><th>Personnes</th><th>Forfait</th><th>Créé le</th></tr></thead>
                <tbody>
                @forelse($groups as $group)
                    <tr>
                        <td><b>{{ $group->nom }}</b>@if($group->coffre_id && $toRenew->has($group->coffre_id)) <span class="adm-tag is-attention" title="Un membre est parti : le propriétaire doit renouveler la clé du coffre.">Clé à renouveler</span>@endif</td>
                        <td data-label="Propriétaire">@if($group->owner)<a href="{{ route('admin.users.show', $group->owner_id) }}">{{ $group->owner->name }}</a><br><small>{{ $group->owner->email }}</small>@else Compte supprimé @endif</td>
                        <td data-label="Personnes">{{ $group->members_count }} / 6 @if($group->invited_count)<small>dont {{ $group->invited_count }} invitée(s)</small>@endif</td>
                        <td data-label="Forfait">@if($group->owner?->isFamilySubscriber())<span class="adm-tag is-bon">Payé</span>@elseif($group->owner?->family_granted_at)<span class="adm-tag is-attention">Offert</span>@else<span class="adm-tag is-mauvais">Inactif</span>@endif</td>
                        <td data-label="Créé le" class="adm-nowrap">{{ Format::date($group->created_at, 'D MMM YYYY') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="adm-empty">Aucun groupe Famille.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-admin.pages :of="$groups" />
    </x-admin.panel>
@endsection
