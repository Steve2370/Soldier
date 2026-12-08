<?php

namespace App\Services\Vault;

use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\PartageElement;
use App\Models\ShareCoffre;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Tout ce qu'un utilisateur peut lire, entièrement chiffré : le client
 * (site ou extension) déchiffre lui-même. Utilisé par l'API v2 et par le site.
 *
 *  - coffres possédés : clé enveloppée par la KEK ;
 *  - coffres partagés (Famille, ancien partage) : clé chiffrée pour l'utilisateur ;
 *  - éléments v1 (nom et URL encore en clair, jusqu'à leur migration) et v2 ;
 *  - partages par élément : clé de l'élément chiffrée pour l'utilisateur.
 */
final class VaultSnapshot
{
    /** @param bool $withTrash éléments en corbeille du propriétaire (30 jours), pour le site */
    public function for(User $user, bool $withTrash = false): array
    {
        $coffres = [];
        $elements = collect();
        $familyVaultIds = FamilyGroup::whereNotNull('coffre_id')->pluck('coffre_id')->all();

        foreach ($user->coffres()->get() as $coffre) {
            $coffres[] = [
                'id' => $coffre->id,
                'nom' => $coffre->nom,
                'proprietaire' => true,
                'famille' => in_array($coffre->id, $familyVaultIds, true),
                'permission' => 'ecriture',
                'rotation_requise' => (bool) $coffre->rotation_requise,
                'data_key_type' => 'kek',
                'data_key_encrypted' => $coffre->data_key_encrypted,
            ];
            $query = $coffre->elements();
            if ($withTrash) {
                $query->withTrashed()->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('deleted_at', '>', now()->subDays(30)));
            }
            $elements = $elements->concat($query->get());
        }

        $partages = ShareCoffre::with(['coffre.elements', 'proprietaire'])
            ->where('destinataire_id', $user->id)->actifs()->get();
        foreach ($partages as $share) {
            if (! $share->coffre) {
                continue;
            }
            $coffres[] = [
                'id' => $share->coffre->id,
                'nom' => $share->coffre->nom,
                'proprietaire' => false,
                'proprietaire_nom' => $share->proprietaire->name ?? null,
                'famille' => in_array($share->coffre->id, $familyVaultIds, true),
                'permission' => $share->permission,
                'data_key_type' => 'rsa',
                'data_key_encrypted' => $share->data_key_destinataire_encrypted,
                'element_ids' => $share->element_ids,
            ];
            $elements = $elements->concat($share->element_ids === null
                ? $share->coffre->elements
                : $share->coffre->elements->whereIn('id', $share->element_ids));
        }

        $partagesElements = PartageElement::with(['element', 'proprietaire'])
            ->where('destinataire_id', $user->id)->actifs()->get()
            ->filter(fn (PartageElement $p) => $p->element !== null && (int) $p->element->version_schema === 2)
            ->map(fn (PartageElement $p) => [
                'id' => $p->id,
                'element' => $this->element($p->element),
                'item_key_encrypted' => $p->item_key_encrypted,
                'permission' => $p->permission,
                'proprietaire_nom' => $p->proprietaire->name ?? null,
            ])->values();

        return [
            'coffres' => $coffres,
            'elements' => $this->elements($elements),
            'partages_elements' => $partagesElements,
        ];
    }

    /** @param Collection<int, ElementCoffre> $elements */
    private function elements(Collection $elements): Collection
    {
        return $elements->unique('id')->map(fn (ElementCoffre $e) => $this->element($e))->values();
    }

    public function element(ElementCoffre $element): array
    {
        $v2 = (int) $element->version_schema === 2;

        return [
            'id' => $element->id,
            'coffre_id' => $element->coffre_id,
            'type' => $element->type,
            'favori' => (bool) $element->favori,
            'version_schema' => $v2 ? 2 : 1,
            'uuid' => $element->uuid,
            'item_key_encrypted' => $v2 ? $element->item_key_encrypted : null,
            'payload_encrypted' => $element->payload_encrypted,
            'iv' => $v2 ? null : $element->iv,
            'auth_tag' => $v2 ? null : $element->auth_tag,
            // Seuls les éléments v1 ont encore nom et URL en clair ; ils disparaissent à la migration.
            'label' => $v2 ? null : $element->label,
            'url' => $v2 ? null : $element->url,
            'supprime_le' => $element->deleted_at?->toISOString(),
            'created_at' => $element->created_at?->toISOString(),
            'updated_at' => $element->updated_at?->toISOString(),
        ];
    }
}
