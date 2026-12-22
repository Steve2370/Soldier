<?php

namespace App\Services\Vault;

use App\Http\Requests\Vault\ClientCryptoRules;
use App\Services\Crypto\MasterAuthToken;
use Illuminate\Http\Request;

/**
 * Preuve demandée au moment même d'une opération sensible (MFA, passkeys, suppression) :
 * une session laissée ouverte ne suffit pas. Le navigateur envoie un jeton dérivé du
 * master password, jamais le master password.
 */
final readonly class MasterPasswordProof
{
    public function __construct(private MasterAuthToken $tokens) {}

    public function check(Request $request): bool
    {
        $request->validate([...ClientCryptoRules::authToken(), 'master_password' => ['prohibited']]);
        $keys = $request->user()->clesUser;

        return $keys !== null && $this->tokens->verify($keys, (string) $request->input('auth_token'));
    }
}
