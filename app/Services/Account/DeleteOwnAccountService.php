<?php

namespace App\Services\Account;

use App\Models\ActivityLog;
use App\Models\FamilyGroup;
use App\Models\FamilyMember;
use App\Models\User;
use App\Services\Admin\RemoveUserAvatar;
use App\Services\Billing\Contracts\FamilyBillingGateway;
use App\Services\Famille\FamilyAccessRevocationService;
use App\Services\Logs\ActivityLogService;
use Illuminate\Support\Facades\DB;

/**
 * Suppression demandée par le titulaire du compte (identité déjà prouvée par l'appelant).
 *
 * L'abonnement est résilié chez Stripe AVANT toute suppression : si Stripe ne répond pas,
 * rien n'est supprimé et le compte ne peut pas continuer à être facturé sans propriétaire.
 */
final readonly class DeleteOwnAccountService
{
    public function __construct(
        private FamilyBillingGateway $billing,
        private FamilyAccessRevocationService $family,
        private RemoveUserAvatar $avatars,
    ) {}

    public function delete(User $user): void
    {
        $cancelled = $this->billing->cancelAll($user);
        $avatar = $user->avatar;

        DB::transaction(function () use ($user): void {
            foreach (FamilyGroup::where('owner_id', $user->id)->get() as $group) {
                $this->family->removeAll($group);
                $group->delete();
            }
            foreach (FamilyMember::where('user_id', $user->id)->get() as $membership) {
                $this->family->remove($membership);
            }

            // Corbeille comprise : la politique de confidentialité promet un effacement immédiat.
            $user->coffres()->withTrashed()->each(function ($vault): void {
                $vault->elements()->withTrashed()->forceDelete();
                $vault->delete();
            });
            $user->clesUser()->delete();
            $user->mfa()->delete();
            $user->passKeys()->delete();
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            ActivityLog::oublierAdresse($user->email);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->forceFill(['avatar' => null, 'remember_token' => null])->save();
            $user->delete();
        });

        $this->avatars->remove($avatar);
        ActivityLogService::log('compte_supprime', 'Compte supprimé par son titulaire', $user->id, ['abonnements_resilies' => $cancelled]);
    }
}
