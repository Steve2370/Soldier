<?php

namespace App\Http\Controllers\Vault;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Vault\AccountKeys;
use App\Services\Vault\VaultSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Données chiffrées du coffre pour le navigateur déverrouillé (jamais déchiffrées ici). */
final class VaultDataController extends Controller
{
    public function __construct(private readonly VaultSnapshot $snapshot, private readonly AccountKeys $accounts) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['user_id' => $user->id, ...$this->snapshot->for($user, true)]);
    }

    /** Matériel du compte et clés des coffres possédés : changement de master password. */
    public function keys(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->clesUser, 409);

        return response()->json([
            'cles' => $this->accounts->material($user->clesUser),
            'coffres' => $user->coffres()->get()->map(fn ($c) => [
                'id' => $c->id,
                'data_key_encrypted' => $c->data_key_encrypted,
            ])->values(),
        ]);
    }
}
