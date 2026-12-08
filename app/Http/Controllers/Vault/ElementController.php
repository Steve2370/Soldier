<?php

namespace App\Http\Controllers\Vault;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vault\ClientCryptoRules;
use App\Models\ElementCoffre;
use App\Models\FamilyGroup;
use App\Models\User;
use App\Services\Logs\ActivityLogService;
use App\Services\Vault\VaultSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Écriture des éléments : le navigateur chiffre (nom, URL et contenu ensemble,
 * avec une clé propre à l'élément), le serveur range les enveloppes.
 * Restent visibles : le type, le favori, le coffre et les dates.
 */
final class ElementController extends Controller
{
    /** ~50 000 caractères de contenu, chiffrés puis encodés en base64. */
    private const int MAX_PAYLOAD = 400_000;

    public function __construct(private readonly VaultSnapshot $snapshot) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'coffre_id' => ['required', 'integer'],
            'type' => ['required', 'string', Rule::in(array_keys(config('vault.payloads')))],
            'favori' => ['sometimes', 'boolean'],
            ...$this->v2Rules(),
        ]);
        /** @var User $user */
        $user = $request->user();
        $vault = $user->coffres()->findOrFail($data['coffre_id']);

        $element = $vault->elements()->create([
            ...$this->v2Columns($data),
            'type' => $data['type'],
            'favori' => (bool) ($data['favori'] ?? false),
        ]);
        ActivityLogService::log('service_cree', 'Élément chiffré ajouté (#'.$element->id.')');

        return response()->json([
            'element' => $this->snapshot->element($element->fresh()),
            'famille' => FamilyGroup::where('coffre_id', $vault->id)->exists(),
        ], 201);
    }

    public function update(Request $request, ElementCoffre $element): JsonResponse
    {
        if ($request->has('item_key_encrypted')) {
            Gate::authorize('rewrite', $element);
            $data = $request->validate($this->v2Rules($element->id));
            if ($element->uuid !== null && $element->uuid !== $data['uuid']) {
                throw ValidationException::withMessages(['uuid' => 'Identifiant d’élément inattendu.']);
            }
            $element->update($this->v2Columns($data));
        } else {
            Gate::authorize('update', $element);
            $data = $request->validate(ClientCryptoRules::envelopeV2('payload_encrypted', self::MAX_PAYLOAD));
            if ((int) $element->version_schema !== 2) {
                throw ValidationException::withMessages(['payload_encrypted' => 'Cet élément doit d’abord être migré.']);
            }
            $element->update(['payload_encrypted' => $data['payload_encrypted']]);
        }
        ActivityLogService::log('service_modifie', 'Élément chiffré modifié (#'.$element->id.')');

        return response()->json(['element' => $this->snapshot->element($element->fresh())]);
    }

    public function destroy(Request $request, ElementCoffre $element): JsonResponse|RedirectResponse
    {
        Gate::authorize('delete', $element);
        $element->delete();
        ActivityLogService::log('service_supprime', 'Élément placé dans la corbeille (#'.$element->id.')');

        return $request->expectsJson()
            ? response()->json(['supprime' => true])
            : redirect()->route('dashboard')->with('toast', [
                'type' => 'warning', 'titre' => 'Service supprimé', 'message' => 'Le service est dans la corbeille pendant 30 jours.',
            ]);
    }

    public function favorite(ElementCoffre $element): JsonResponse
    {
        Gate::authorize('update', $element);
        $element->update(['favori' => ! $element->favori]);

        return response()->json(['favori' => (bool) $element->favori]);
    }

    /** Passage v1 → v2 des éléments possédés, par lots, après déchiffrement dans le navigateur. */
    public function migrate(Request $request): JsonResponse
    {
        $request->validate([
            'elements' => ['required', 'array', 'min:1', 'max:200'],
            'elements.*.id' => ['required', 'integer', 'distinct'],
            ...collect($this->v2Rules())->mapWithKeys(fn ($rules, $field) => ["elements.*.$field" => $field === 'uuid'
                ? [...$rules, 'distinct'] : $rules])->all(),
        ]);
        /** @var User $user */
        $user = $request->user();
        $items = collect($request->input('elements'))->keyBy(fn ($item) => (int) $item['id']);

        $migrated = DB::transaction(function () use ($user, $items): int {
            $elements = ElementCoffre::withTrashed()->whereIn('id', $items->keys())
                ->whereHas('coffre', fn ($q) => $q->where('user_id', $user->id))
                ->where('version_schema', '<', 2)->lockForUpdate()->get();
            foreach ($elements as $element) {
                $element->update($this->v2Columns($items[$element->id]));
            }

            return $elements->count();
        });
        if ($migrated > 0) {
            ActivityLogService::log('coffre_migre_v2', "$migrated élément(s) rechiffré(s) avec une clé propre");
        }

        return response()->json(['migres' => $migrated]);
    }

    private function v2Rules(?int $ignore = null): array
    {
        return [
            'uuid' => ['required', 'string', 'regex:/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
                Rule::unique('elements_coffres', 'uuid')->ignore($ignore)],
            'version_schema' => ['required', 'integer', 'in:2'],
            ...ClientCryptoRules::envelopeV2('item_key_encrypted', 200),
            ...ClientCryptoRules::envelopeV2('payload_encrypted', self::MAX_PAYLOAD),
        ];
    }

    /** Colonnes d'un élément v2 : plus aucun nom, URL ni favicon en clair. */
    private function v2Columns(array $data): array
    {
        return [
            'uuid' => $data['uuid'],
            'version_schema' => 2,
            'item_key_encrypted' => $data['item_key_encrypted'],
            'payload_encrypted' => $data['payload_encrypted'],
            'label' => '',
            'url' => null,
            'favicon_url' => null,
            'iv' => '',
            'auth_tag' => '',
        ];
    }
}
