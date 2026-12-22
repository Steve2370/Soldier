<x-emails.layout :sujet="$proprietaire->name.' vous invite dans son groupe Soldier Famille'" :preheader="'Votre accord est nécessaire pour rejoindre le groupe de '.$proprietaire->name.'.'">
    <x-emails.icon name="users-blue" alt="Groupe" />
    <x-emails.title>Invitation à un groupe Famille</x-emails.title>
    <x-emails.text><strong style="color:#eef3f8;">{{ $proprietaire->name }}</strong> vous invite dans son groupe Soldier Famille. Rien n’est partagé tant que vous n’avez pas accepté.</x-emails.text>

    <x-emails.panel title="Invitation">
        <x-emails.row label="De">{{ $proprietaire->name }} ({{ $proprietaire->email }})</x-emails.row>
        <x-emails.row label="Envoyée le">{{ now()->format('d/m/Y à H:i') }}</x-emails.row>
    </x-emails.panel>

    <x-emails.button :href="url('/famille')">Voir l’invitation →</x-emails.button>
    <x-emails.text muted>Si vous ne connaissez pas cette personne, refusez l’invitation ou ignorez ce courriel.</x-emails.text>
    <x-emails.signature />
</x-emails.layout>
