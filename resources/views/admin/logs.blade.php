@extends('layouts.admin')
@section('title', 'Journal, administration')

@section('admin')
    <x-admin.head title="Journal d’activité" sub="Tout ce qui s’est passé ces 90 derniers jours. Ensuite, les entrées sont effacées." />
    <form method="GET" class="adm-panel adm-filters">
        <div class="adm-wide"><label for="j-q">Nom, courriel, IP ou détail</label><input id="j-q" type="search" name="q" value="{{ $filters['q'] }}" class="input"></div>
        <div><label for="j-cat">Catégorie</label>
            <select id="j-cat" name="categorie" class="input">
                <option value="">Toutes</option>
                @foreach(\App\Services\Insights\LogCatalog::CATEGORIES as $key => $label)<option value="{{ $key }}" @selected($filters['categorie'] === $key)>{{ $label }}</option>@endforeach
            </select></div>
        <div><label for="j-from">Du</label><input id="j-from" type="date" name="date_from" value="{{ $filters['date_from'] }}" class="input"></div>
        <div><label for="j-to">Au</label><input id="j-to" type="date" name="date_to" value="{{ $filters['date_to'] }}" class="input"></div>
        @if($filters['user_id'])<input type="hidden" name="user_id" value="{{ $filters['user_id'] }}">@endif
        <div class="adm-actions">
            <button type="submit" class="btn-primary">Filtrer</button>
            <a href="{{ route('admin.logs') }}" class="btn-secondary">Effacer</a>
            <a href="{{ route('admin.logs.export', array_filter($filters)) }}" class="btn-secondary">Télécharger (CSV)</a>
        </div>
    </form>
    @if($filters['user_id'])<p class="adm-note">Compte n° {{ $filters['user_id'] }} seulement.</p>@endif
    <x-admin.panel :title="\App\Services\Insights\Format::number($logs->total()).' entrée(s)'" flush><x-admin.log-rows :logs="$logs" /><x-admin.pages :of="$logs" /></x-admin.panel>
@endsection
