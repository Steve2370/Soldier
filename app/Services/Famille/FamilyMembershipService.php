<?php

namespace App\Services\Famille;

use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\ShareCoffre;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invitation d'un membre, effective seulement après son accord : la clé du coffre Famille a été chiffrée pour lui dans le
 * navigateur du propriétaire (RSA-OAEP) ; le serveur range l'enveloppe.
 */
final readonly class FamilyMembershipService
{
    public function candidate(FamilyGroup $group, User $owner, string $email): User
    {
        $recipient = User::with('clesUser')->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->first();
        if (! $recipient) {
            throw ValidationException::withMessages(['email' => 'Cet email n’est pas enregistré sur Soldier.']);
        }
        if ($recipient->id === $owner->id) {
            throw ValidationException::withMessages(['email' => 'Vous ne pouvez pas vous inviter vous-même.']);
        }
        if ($group->isFull() || $group->members()->where('user_id', $recipient->id)->exists()) {
            throw ValidationException::withMessages(['email' => 'Groupe complet ou utilisateur déjà membre.']);
        }
        if (! $recipient->clesUser?->public_key || ! $group->coffre_id) {
            throw ValidationException::withMessages(['email' => 'Le destinataire doit d’abord initialiser son coffre.']);
        }

        return $recipient;
    }

    public function invite(FamilyGroup $group, User $recipient, string $envelope): FamilyMember
    {
        return DB::transaction(function () use ($group, $recipient, $envelope): FamilyMember {
            $group = FamilyGroup::query()->lockForUpdate()->findOrFail($group->id);
            $this->candidate($group, $group->owner, $recipient->email);
            $vault = $group->owner->coffres()->findOrFail($group->coffre_id);
            ShareCoffre::updateOrCreate(['coffre_id' => $vault->id, 'destinataire_id' => $recipient->id], [
                'proprietaire_id' => $group->owner_id, 'family_group_id' => $group->id,
                'data_key_destinataire_encrypted' => $envelope, 'permission' => 'ecriture',
                'statut' => 'en_entente', 'accepte_le' => null, 'expire_le' => null, 'element_ids' => null,
            ]);

            return $group->members()->create(['user_id' => $recipient->id, 'role' => 'member', 'joined_at' => null]);
        });
    }

    /** Accord de la personne invitée : le coffre Famille ne lui est visible qu'à partir d'ici. */
    public function accept(FamilyMember $membership): void
    {
        DB::transaction(function () use ($membership): void {
            $membership = FamilyMember::query()->lockForUpdate()->findOrFail($membership->id);
            ShareCoffre::where('family_group_id', $membership->family_group_id)
                ->where('destinataire_id', $membership->user_id)->where('statut', 'en_entente')
                ->update(['statut' => 'accepte', 'accepte_le' => now()]);
            $membership->update(['joined_at' => now()]);
        });
    }
}
