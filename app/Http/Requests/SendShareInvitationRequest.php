<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Partage par élément : le navigateur a déjà chiffré la clé de chaque élément
 * pour chaque destinataire (RSA-OAEP-4096). Le serveur ne voit aucune clé en clair.
 */
class SendShareInvitationRequest extends FormRequest
{
    /** Bloc RSA-4096 encodé en base64 (512 octets). */
    public const string WRAPPED_KEY = '/^[A-Za-z0-9+\/]{683}=$/';

    public function authorize(): bool
    {
        return $this->user() !== null
            && (! $this->boolean('partage_groupe') || $this->user()->hasFamilyPlan());
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            // Older clients omit this field: absence means individual, never family.
            'partage_groupe' => ['sometimes', 'required', 'boolean'],
            'coffre_id' => ['required', 'integer', 'exists:coffres,id'],
            'email' => [Rule::excludeIf($this->boolean('partage_groupe')), 'required', 'string', 'email', 'max:255'],
            'permission' => ['required', Rule::in(['lecture', 'ecriture'])],
            'element_ids' => ['required', 'array', 'min:1', 'max:200'],
            'element_ids.*' => ['integer', 'distinct', 'exists:elements_coffres,id'],
            'destinataires' => ['required', 'array', 'min:1', 'max:10'],
            'destinataires.*.id' => ['required', 'integer', 'distinct'],
            'destinataires.*.cles' => ['required', 'array'],
            'destinataires.*.cles.*' => ['required', 'string', 'regex:'.self::WRAPPED_KEY],
        ];
    }

    public function messages(): array
    {
        return [
            'partage_groupe.*' => 'Choisissez un utilisateur ou votre groupe famille.',
            'coffre_id.required' => 'Sélectionnez un coffre à partager.',
            'email.required' => 'Indiquez l’email du destinataire.',
            'email.email' => 'Indiquez une adresse email valide.',
            'element_ids.required' => 'Sélectionnez au moins un élément à partager.',
            'element_ids.min' => 'Sélectionnez au moins un élément à partager.',
            'permission.*' => 'Choisissez une permission de lecture ou d’écriture.',
            'destinataires.*' => 'Les clés chiffrées pour le destinataire sont invalides.',
        ];
    }
}
