<?php

namespace App\Policies;

use App\Models\ElementCoffre;
use App\Models\PartageElement;
use App\Models\User;

/**
 * Trois façons d'accéder à un élément :
 *  - propriétaire du coffre (détient la clé du coffre par sa KEK) ;
 *  - partage de coffre (Famille, ou partage historique) : clé du coffre chiffrée pour lui ;
 *  - partage par élément : seule la clé de CET élément est chiffrée pour lui.
 */
final class ElementCoffrePolicy
{
    public function view(User $user, ElementCoffre $element): bool
    {
        return $this->holdsVaultKey($user, $element) || $this->itemShare($user, $element)->exists();
    }

    /** Modifier le contenu (avec la clé de l'élément). */
    public function update(User $user, ElementCoffre $element): bool
    {
        return $this->holdsVaultKey($user, $element, true)
            || $this->itemShare($user, $element)->where('permission', 'ecriture')->exists();
    }

    /** Remplacer la clé de l'élément (migration v2, rotation) : il faut la clé du coffre. */
    public function rewrite(User $user, ElementCoffre $element): bool
    {
        return $this->holdsVaultKey($user, $element, true);
    }

    /** Corbeille : jamais par un simple partage d'élément. */
    public function delete(User $user, ElementCoffre $element): bool
    {
        return $this->holdsVaultKey($user, $element, true);
    }

    private function holdsVaultKey(User $user, ElementCoffre $element, bool $write = false): bool
    {
        if ($element->coffre->user_id === $user->id) {
            return true;
        }

        return $element->coffre->partages()
            ->where('destinataire_id', $user->id)
            ->actifs()
            ->pourElement($element->id)
            ->when($write, fn ($q) => $q->where('permission', 'ecriture'))
            ->exists();
    }

    private function itemShare(User $user, ElementCoffre $element)
    {
        return PartageElement::where('element_id', $element->id)->where('destinataire_id', $user->id)->actifs();
    }
}
