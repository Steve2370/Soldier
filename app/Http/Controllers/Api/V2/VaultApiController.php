<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Models\ElementCoffre;
use App\Models\PartageElement;
use App\Models\ShareCoffre;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Coffre complet, chiffré : tout ce que le client doit déchiffrer lui-même.
 *
 *  - coffres possédés : clé enveloppée par la KEK ;
 *  - coffres partagés (Famille, ancien partage) : clé chiffrée pour le destinataire ;
 *  - éléments v1 (nom et URL encore en clair) et v2 (tout chiffré) ;
 *  - partages par élément : clé de l'élément chiffrée pour le destinataire.
 */
final class VaultApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $coffres = [];
        $elements = collect();

        foreach ($user->coffres()->with('elements')->get() as $coffre) {
            $coffres[] = [
                'id' => $coffre->id,
                'nom' => $coffre->nom,
                'proprietaire' => true,
                'rotation_requise' => (bool) $coffre->rotation_requise,
                'data_key_type' => 'kek',
                'data_key_encrypted' => $coffre->data_key_encrypted,
            ];
            $elements = $elements->concat($coffre->elements);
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
                'permission' => $share->permission,
                'data_key_type' => 'rsa',
                'data_key_encrypted' => $share->data_key_destinataire_encrypted,
            ];
            $visibles = $share->element_ids === null
                ? $share->coffre->elements
                : $share->coffre->elements->whereIn('id', $share->element_ids);
            $elements = $elements->concat($visibles);
        }

        $partagesElements = PartageElement::with(['element', 'proprietaire'])
            ->where('destinataire_id', $user->id)->actifs()->get()
            ->filter(fn (PartageElement $p) => $p->element !== null && (int) $p->element->version_schema === 2)
            ->map(fn (PartageElement $p) => [
                'element' => $this->element($p->element),
                'item_key_encrypted' => $p->item_key_encrypted,
                'permission' => $p->permission,
                'proprietaire_nom' => $p->proprietaire->name ?? null,
            ])->values();

        return response()->json([
            'coffres' => $coffres,
            'elements' => $elements->unique('id')->map(fn (ElementCoffre $e) => $this->element($e))->values(),
            'partages_elements' => $partagesElements,
        ]);
    }

    private function element(ElementCoffre $element): array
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
            'created_at' => $element->created_at?->toISOString(),
            'updated_at' => $element->updated_at?->toISOString(),
        ];
    }
}
