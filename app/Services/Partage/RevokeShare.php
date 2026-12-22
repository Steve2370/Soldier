<?php

namespace App\Services\Partage;

use App\Models\InvitationPartage;
use App\Models\PartageElement;
use App\Models\ShareCoffre;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retire l'accès à un élément ou à un coffre ET les invitations encore ouvertes qui le redonneraient :
 * une seconde invitation non acceptée contient elle aussi la clé de l'élément.
 */
final class RevokeShare
{
    public function revokeItem(PartageElement $share): void
    {
        DB::transaction(function () use ($share): void {
            $email = $share->destinataire?->email;
            $share->delete();
            if ($email === null) {
                return;
            }
            $this->openInvitations($share->proprietaire_id, $email)->lockForUpdate()->get()
                ->each(fn (InvitationPartage $invitation) => $this->withoutElement($invitation, (int) $share->element_id));
        });
    }

    public function revokeVault(ShareCoffre $share): void
    {
        DB::transaction(function () use ($share): void {
            $email = $share->destinataire?->email;
            $share->delete();
            if ($email !== null) {
                $this->openInvitations($share->proprietaire_id, $email)->where('coffre_id', $share->coffre_id)
                    ->update(['statut' => 'expiree', 'traitee_le' => now()]);
            }
        });
    }

    /** @return Builder<InvitationPartage> */
    private function openInvitations(int $ownerId, string $email): Builder
    {
        return InvitationPartage::where('expediteur_id', $ownerId)
            ->whereRaw('LOWER(email_destinataire) = ?', [mb_strtolower($email)])
            ->where('statut', 'en_attente');
    }

    private function withoutElement(InvitationPartage $invitation, int $elementId): void
    {
        $keys = $invitation->item_keys ?? [];
        if (! array_key_exists($elementId, $keys)) {
            return;
        }
        unset($keys[$elementId]);
        $invitation->update($keys === [] ? ['statut' => 'expiree', 'traitee_le' => now(), 'item_keys' => []] : [
            'item_keys' => $keys,
            'element_ids' => array_values(array_diff($invitation->element_ids ?? [], [$elementId])),
        ]);
    }
}
