<x-emails.layout :sujet="$titre" :preheader="$detail">
    <x-emails.icon name="shieldcheck-neon" alt="Bouclier" />
    <x-emails.title>{{ $titre }}</x-emails.title>
    <x-emails.text>Bonjour <strong style="color:#eef3f8;">{{ $user->name }}</strong>,<br>{{ $detail }}</x-emails.text>

    <x-emails.panel title="Détails" tone="neon">
        <x-emails.row>Date : {{ $date }}</x-emails.row>
        @if($ip)<x-emails.row>Adresse IP : {{ $ip }}</x-emails.row>@endif
    </x-emails.panel>

    <x-emails.button :href="config('app.url').'/settings'">Mes paramètres de sécurité</x-emails.button>
    <x-emails.signature>Vous n’êtes pas à l’origine de cette action ? Changez votre mot de passe et votre master password immédiatement.<br></x-emails.signature>
</x-emails.layout>
