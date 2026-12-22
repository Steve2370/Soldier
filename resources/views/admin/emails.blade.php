@extends('layouts.admin')
@section('title', 'Courriels, administration')

@section('admin')
    <x-admin.head title="Écrire aux utilisateurs" sub="Le courriel part tout de suite, depuis noreply@soldierkey.com." />
    <form method="POST" action="{{ route('admin.mail.envoyer') }}" class="adm-panel adm-form">
        @csrf
        <fieldset>
            <legend>Destinataires</legend>
            @foreach(['user' => 'Une seule personne', 'abonnes' => "Abonnés Famille ({$subscribers})", 'tous' => "Tous les comptes ({$users->count()})"] as $value => $label)
                <label class="adm-check"><input type="radio" name="destinataire" value="{{ $value }}" @checked(old('destinataire', 'user') === $value)> {{ $label }}</label>
            @endforeach
        </fieldset>
        <div class="adm-recipient">
            <label for="m-user">Personne</label>
            <select id="m-user" name="user_id" class="input">
                <option value="">Choisir un compte</option>
                @foreach($users as $u)<option value="{{ $u->id }}" @selected((string) old('user_id') === (string) $u->id)>{{ $u->name }} ({{ $u->email }})</option>@endforeach
            </select>
        </div>
        <div><label for="m-subject">Sujet</label><input id="m-subject" type="text" name="sujet" value="{{ old('sujet') }}" maxlength="255" class="input" required></div>
        <div><label for="m-body">Message</label><textarea id="m-body" name="contenu" class="input" rows="9" required>{{ old('contenu') }}</textarea></div>
        <div><button type="submit" class="btn-primary">Envoyer</button></div>
    </form>
@endsection
