<x-emails.layout sujet="Confirmez l’ouverture de votre coffre Soldier" :preheader="'Votre code : '.$code.' — valable 10 minutes.'">
    <x-emails.icon name="clock-blue" alt="Horloge" />
    <x-emails.title>Confirmez que c’est bien vous</x-emails.title>
    <x-emails.text>Bonjour <strong style="color:#eef3f8;">{{ $user->name }}</strong>,<br>votre coffre s’ouvre maintenant directement dans votre navigateur. Entrez ce code pour l’activer. Il ne sera demandé qu’une seule fois.</x-emails.text>

    <x-emails.code expire="Ce code expire dans 10 minutes.">{{ $code }}</x-emails.code>

    <x-emails.notice>
        Vous n’essayez pas d’ouvrir votre coffre ? Quelqu’un connaît peut-être le mot de passe de votre compte : changez-le dès maintenant et ne communiquez jamais ce code.
    </x-emails.notice>

    <x-emails.button :href="config('app.url').'/deverrouiller'">Ouvrir mon coffre</x-emails.button>
    <x-emails.signature />
</x-emails.layout>
