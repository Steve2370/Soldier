<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Controllers\Controller;
use App\Services\Vault\VaultSnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Coffre complet, chiffré, pour l'extension (voir VaultSnapshot). */
final class VaultApiController extends Controller
{
    public function index(Request $request, VaultSnapshot $snapshot): JsonResponse
    {
        return response()->json($snapshot->for($request->user()));
    }
}
