<?php

namespace App\Http\Requests\Settings;

use App\Http\Requests\Vault\ClientCryptoRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Changement de master password, calculé entièrement dans le navigateur :
 * preuve de l'ancien (jeton), nouvelles enveloppes et nouveau jeton.
 */
class ChangerMotDePasseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $keys = collect(ClientCryptoRules::accountKeys('cles'))
            ->reject(fn ($rules, $field) => $field === 'cles.public_key')->all();

        return [
            ...ClientCryptoRules::authToken('auth_token'),
            ...ClientCryptoRules::authToken('nouveau_auth_token'),
            ...$keys,
            'coffres' => ['present', 'array', 'max:500'],
            'coffres.*.id' => ['required', 'integer', 'distinct'],
            ...ClientCryptoRules::envelopeV1('coffres.*.data_key_encrypted', 44),
            'ancien_master_password' => ['prohibited'],
            'nouveau_master_password' => ['prohibited'],
        ];
    }
}
