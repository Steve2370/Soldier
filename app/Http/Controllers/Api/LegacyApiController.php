<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API v1 (extension 1.x) : elle déchiffrait le coffre sur le serveur avec le master
 * password. Fermée depuis la bascule zero-knowledge ; seule la déconnexion reste,
 * car l'extension 2.x l'utilise pour révoquer son jeton.
 */
final class LegacyApiController extends Controller
{
    public function gone(): JsonResponse
    {
        return response()->json([
            'error' => 'extension_obsolete',
            'message' => 'Cette version de l’extension n’est plus prise en charge. Mettez à jour l’extension Soldier (2.0 ou plus récente).',
        ], 410);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Déconnecté.']);
    }
}
