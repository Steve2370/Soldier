<x-emails.layout sujet="Mot de passe oublié — Soldier" :preheader="$url ? 'Choisissez un nouveau mot de passe. Lien valable 30 minutes.' : 'Ce compte ne peut pas être réinitialisé par courriel.'">
    <x-emails.icon name="lock-amber" alt="Cadenas" />
    <x-emails.title>Mot de passe oublié</x-emails.title>
    @if($url)
        <x-emails.text>Bonjour <strong style="color:#eef3f8;">{{ $user->name }}</strong>,<br>quelqu’un a demandé un nouveau mot de passe pour votre compte Soldier. Si c’est vous, choisissez-le ici.</x-emails.text>

        <x-emails.button :href="$url">Choisir un nouveau mot de passe →</x-emails.button>

        <x-emails.text muted>Ce lien expire dans <strong style="color:#c3cedb;">30 minutes</strong> et ne sert qu’une fois.<br>Ce n’était pas vous ? Ignorez ce courriel : votre mot de passe reste le même.</x-emails.text>

        @if($fournisseur)
            <x-emails.text muted>Vous vous connectez d’habitude avec {{ $fournisseur }} : cela fonctionne toujours, sans mot de passe.</x-emails.text>
        @endif

        <x-emails.notice>
            Ce lien change seulement le mot de passe de connexion. Votre <strong style="color:#f2b544;">master password</strong> et votre coffre restent les mêmes, et Soldier ne vous demandera jamais votre master password par courriel.
        </x-emails.notice>

        <x-emails.text muted align="left">Le bouton ne fonctionne pas ? Copiez ce lien dans votre navigateur :<br>
            <a href="{{ $url }}" style="color:#4fc3f7; font-size:12px; word-break:break-all;">{{ $url }}</a>
        </x-emails.text>
    @else
        <x-emails.text>Bonjour <strong style="color:#eef3f8;">{{ $user->name }}</strong>,<br>quelqu’un a demandé un nouveau mot de passe pour votre compte Soldier. Ce compte ne peut pas être réinitialisé par courriel, car son coffre n’a pas été ouvert depuis notre changement de système de chiffrement.</x-emails.text>

        <x-emails.notice>
            Pour y accéder, connectez-vous avec {{ $fournisseur ? $fournisseur.', ' : '' }}votre mot de passe actuel ou une passkey. Si ce n’est plus possible, écrivez à support@soldierkey.com.
        </x-emails.notice>

        <x-emails.text muted>Ce n’était pas vous ? Ignorez ce courriel : rien n’a changé.</x-emails.text>
    @endif
    <x-emails.signature />
</x-emails.layout>
