<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Vault\ClientCryptoRules;
use App\Rules\MotDePasseCompte;
use App\Services\Auth\UnverifiedAccountRelease;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class InscriptionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:255', function ($attribute, $value, $fail) {
                if (DB::table('users')->whereRaw('LOWER(email) = ?', [$value])->exists()
                    && ! app(UnverifiedAccountRelease::class)->isReleasable((string) $value)) {
                    $fail('Cette adresse email est déjà utilisée.');
                }
            }],
            'password' => ['required', 'string', 'confirmed', new MotDePasseCompte([$this->input('email'), $this->input('name')])],
            // Le master password ne quitte pas le navigateur : seules les clés qu'il
            // y a générées (chiffrées) et le jeton d'autorisation sont envoyés.
            ...ClientCryptoRules::accountKeys('cles'),
            ...ClientCryptoRules::envelopeV1('coffre.data_key_encrypted', 44),
            ...ClientCryptoRules::authToken(),
            'master_password' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Le nom est obligatoire.',
            'name.min' => 'Le nom doit contenir au moins 2 caractères.',
            'email.required' => 'L\'adresse email est obligatoire.',
            'email.email' => 'L\'adresse email n\'est pas valide.',
            'email.unique' => 'Cette adresse email est déjà utilisée.',
            'password.required' => 'Le mot de passe est obligatoire.',
            'password.confirmed' => 'Les mots de passe ne correspondent pas.',
        ];
    }
}
