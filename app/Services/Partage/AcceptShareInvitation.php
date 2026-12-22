<?php

namespace App\Services\Partage;

use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\InvitationPartage;
use App\Models\PartageElement;
use App\Models\ShareCoffre;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcceptShareInvitation
{
    /**
     * Invitation par élément → une ligne partages_elements par élément (clé de l'élément).
     * Ancienne invitation de coffre → shares_coffre (clé du coffre), inchangé.
     *
     * @return array{invitation: InvitationPartage, nouveau: bool, elements: int}
     */
    public function accept(User $recipient, string $token): array
    {
        return DB::transaction(function () use ($recipient, $token): array {
            $hash = hash('sha256', $token);
            $preview = InvitationPartage::where('token_hash', $hash)->firstOrFail();
            // Match the lock order used by family removal: group, then invitation.
            $group = $preview->family_group_id
                ? FamilyGroup::query()->lockForUpdate()->findOrFail($preview->family_group_id)
                : FamilyGroup::where('coffre_id', $preview->coffre_id)->lockForUpdate()->first();
            if ($group) {
                abort_unless($group->members()->acceptes()->where('user_id', $recipient->id)->exists(), 403);
            }
            $invitation = InvitationPartage::whereKey($preview->id)->where('statut', 'en_attente')
                ->where('expire_le', '>', now())->lockForUpdate()->firstOrFail();
            abort_unless(mb_strtolower($invitation->email_destinataire) === mb_strtolower($recipient->email), 403);
            abort_unless($recipient->hasVerifiedEmail(), 403);
            if (! $invitation->coffre || ! $invitation->expediteur) {
                throw ValidationException::withMessages(['invitation' => 'Ce partage doit être renvoyé par son propriétaire.']);
            }

            // Serializes different invitations for the same vault as well.
            $invitation->coffre()->lockForUpdate()->firstOrFail();

            if (is_array($invitation->item_keys) && $invitation->item_keys !== []) {
                $count = $this->acceptItems($invitation, $recipient);
                $invitation->update(['statut' => 'acceptee', 'traitee_le' => now()]);

                return ['invitation' => $invitation, 'nouveau' => $count > 0, 'elements' => $count];
            }

            if (! $invitation->data_key_encrypted) {
                throw ValidationException::withMessages(['invitation' => 'Ce partage doit être renvoyé par son propriétaire.']);
            }
            $share = ShareCoffre::firstOrCreate([
                'coffre_id' => $invitation->coffre_id, 'destinataire_id' => $recipient->id,
            ], [
                'proprietaire_id' => $invitation->expediteur_id,
                'data_key_destinataire_encrypted' => $invitation->data_key_encrypted,
                'permission' => $invitation->permission, 'expire_le' => $invitation->expire_le,
                'statut' => 'accepte', 'accepte_le' => now(),
                'element_ids' => $invitation->element_ids, 'family_group_id' => $invitation->family_group_id,
            ]);
            $invitation->update(['statut' => 'acceptee', 'traitee_le' => now()]);

            return ['invitation' => $invitation, 'nouveau' => $share->wasRecentlyCreated, 'elements' => count($invitation->element_ids ?? [])];
        });
    }

    private function acceptItems(InvitationPartage $invitation, User $recipient): int
    {
        // Only items still in the sender's vault: never a key for something moved or deleted.
        $elements = ElementCoffre::where('coffre_id', $invitation->coffre_id)
            ->whereIn('id', array_map('intval', array_keys($invitation->item_keys)))
            ->where('version_schema', 2)->pluck('id');
        foreach ($elements as $id) {
            PartageElement::updateOrCreate(['element_id' => $id, 'destinataire_id' => $recipient->id], [
                'proprietaire_id' => $invitation->expediteur_id,
                'item_key_encrypted' => $invitation->item_keys[(string) $id],
                'permission' => $invitation->permission,
                'expire_le' => null,
                'invitation_id' => $invitation->id,
            ]);
        }

        return $elements->count();
    }
}
