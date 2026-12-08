<?php

namespace App\Services\Partage;

use App\Mail\InvitationPartageMail;
use App\Models\Coffre;
use App\Models\FamilyGroup;
use App\Models\InvitationPartage;
use App\Models\ShareCoffre;
use App\Models\User;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invitations de partage PAR ÉLÉMENT (zero-knowledge).
 *
 *  1. le navigateur demande les clés publiques des destinataires (recipients()) ;
 *  2. il chiffre la clé de chaque élément choisi pour chacun d'eux ;
 *  3. send() vérifie que chaque destinataire attendu a exactement une clé par
 *     élément, puis crée les invitations. Le destinataire ne reçoit jamais la
 *     clé du coffre : il ne peut lire que les éléments partagés.
 */
final readonly class SendShareInvitations
{
    public function __construct(
        private ShareAudienceResolver $audiences,
        private MailDeliveryInterface $mailDelivery,
    ) {}

    /** @return Collection<int, array{id: int, name: string, email: string, public_key: string}> */
    public function recipients(User $sender, bool $family, ?string $email, ?int $vaultId = null): Collection
    {
        $audience = $vaultId !== null
            ? $this->audience($sender, $family, $email, $vaultId)
            : $this->audiences->resolve($sender, $family, $email);

        return $audience['recipients']->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'public_key' => $u->clesUser->public_key,
        ])->values();
    }

    /** @return array{created: int, sent: int} */
    public function send(User $sender, array $input): array
    {
        $vault = Coffre::findOrFail($input['coffre_id']);
        abort_unless($vault->user_id === $sender->id, 403);

        $elementIds = collect($input['element_ids'])->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $elements = $vault->elements()->whereIn('id', $elementIds)->get();
        if ($elements->count() !== $elementIds->count()) {
            throw ValidationException::withMessages(['element_ids' => 'Un ou plusieurs éléments ne correspondent pas à ce coffre.']);
        }
        if ($elements->contains(fn ($e) => (int) $e->version_schema !== 2)) {
            throw ValidationException::withMessages(['element_ids' => 'Ouvrez d’abord votre coffre pour terminer sa mise à niveau, puis réessayez.']);
        }

        $family = (bool) ($input['partage_groupe'] ?? false);
        $audience = $this->audience($sender, $family, $input['email'] ?? null, $vault->id);

        $sent = collect($input['destinataires'])->keyBy(fn ($r) => (int) $r['id']);
        $expected = $audience['recipients']->pluck('id')->sort()->values();
        if ($sent->keys()->sort()->values()->all() !== $expected->all()) {
            throw ValidationException::withMessages(['destinataires' => 'La liste des destinataires a changé. Réessayez.']);
        }
        foreach ($sent as $recipient) {
            $keys = collect($recipient['cles'])->keys()->map(fn ($id) => (int) $id)->sort()->values();
            if ($keys->all() !== $elementIds->all()) {
                throw ValidationException::withMessages(['destinataires' => 'Chaque élément doit être chiffré pour chaque destinataire.']);
            }
        }

        $messages = DB::transaction(function () use ($audience, $sent, $sender, $vault, $elementIds, $input): array {
            $messages = [];
            foreach ($audience['recipients'] as $recipient) {
                $token = bin2hex(random_bytes(32));
                InvitationPartage::create([
                    'family_group_id' => $audience['family_group_id'],
                    'coffre_id' => $vault->id,
                    'expediteur_id' => $sender->id,
                    'email_destinataire' => $recipient->email,
                    'token_hash' => hash('sha256', $token),
                    'data_key_encrypted' => null,
                    'item_keys' => collect($sent[$recipient->id]['cles'])->mapWithKeys(fn ($key, $id) => [(string) (int) $id => $key])->all(),
                    'permission' => $input['permission'],
                    'statut' => 'en_attente',
                    'expire_le' => now()->addHours(72),
                    'element_ids' => $elementIds->all(),
                ]);
                $messages[] = [$recipient->email, new InvitationPartageMail(
                    $sender, $recipient->email, $vault->nom, $input['permission'], route('partage.accepter', $token)
                )];
            }

            return $messages;
        });

        $delivered = 0;
        foreach ($messages as [$email, $message]) {
            $delivered += (int) $this->mailDelivery->send($email, $message);
        }

        return ['created' => count($messages), 'sent' => $delivered];
    }

    /**
     * Destinataires réels : ceux qui détiennent déjà la clé de tout le coffre
     * (Famille, ancien partage) n'ont besoin d'aucune invitation.
     */
    private function audience(User $sender, bool $family, ?string $email, int $vaultId): array
    {
        $audience = $this->audiences->resolve($sender, $family, $email);
        $this->guardFamilyVault($vaultId, $family, $audience['recipients']);
        $existing = ShareCoffre::where('coffre_id', $vaultId)->pluck('destinataire_id');
        $audience['recipients'] = $audience['recipients']->reject(fn (User $u) => $existing->contains($u->id))->values();
        if ($audience['recipients']->isEmpty()) {
            throw ValidationException::withMessages([$family ? 'partage_groupe' : 'email' => $family
                ? 'Ce coffre est déjà partagé avec tous les membres de votre groupe.'
                : 'Ce coffre est déjà partagé avec cet utilisateur.']);
        }

        return $audience;
    }

    /** Le coffre Famille n'est partagé qu'avec les membres du groupe. */
    private function guardFamilyVault(int $vaultId, bool $family, Collection $recipients): void
    {
        if ($family) {
            return;
        }
        $group = FamilyGroup::where('coffre_id', $vaultId)->first();
        if ($group && $recipients->contains(fn (User $u) => ! $group->members()->where('user_id', $u->id)->exists())) {
            throw ValidationException::withMessages(['email' => 'Le coffre famille est réservé aux membres de ce groupe. Choisissez un coffre personnel pour partager avec une autre personne.']);
        }
    }
}
