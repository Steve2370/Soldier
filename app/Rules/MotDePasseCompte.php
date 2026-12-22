<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Nouveau mot de passe du compte : long, absent des listes de mots de passe divulgués et
 * sans rapport évident avec la personne ou le service. Aucune règle de composition
 * (majuscule, chiffre…) : la longueur protège mieux. La vérification est locale, rien
 * n'est envoyé à un service tiers.
 */
final readonly class MotDePasseCompte implements ValidationRule
{
    public const int LONGUEUR_MIN = 12;

    /** bcrypt ignore ce qui dépasse 72 octets : mieux vaut refuser que tronquer en silence. */
    private const int OCTETS_MAX = 72;

    private const array MOTS_DU_SERVICE = ['soldier', 'soldierkey'];

    /** @param array<int, mixed> $personnel adresse et nom de la personne */
    public function __construct(private array $personnel = []) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = is_string($value) ? $value : '';
        if (mb_strlen($value) < self::LONGUEUR_MIN) {
            $fail('Le mot de passe doit contenir au moins '.self::LONGUEUR_MIN.' caractères.');
        } elseif (strlen($value) > self::OCTETS_MAX) {
            $fail('Le mot de passe ne peut pas dépasser '.self::OCTETS_MAX.' octets.');
        } elseif ($this->estDevinable(mb_strtolower($value))) {
            $fail('Ce mot de passe est trop facile à deviner ou figure dans une fuite connue. Choisissez-en un autre.');
        }
    }

    private function estDevinable(string $value): bool
    {
        if (count(array_unique(mb_str_split($value))) < 5) {
            return true;
        }
        // Une fois le mot connu retiré, il doit rester de quoi former un vrai mot de passe.
        foreach ([...self::MOTS_DU_SERVICE, ...$this->motsPersonnels()] as $mot) {
            if (str_contains($value, $mot) && mb_strlen(str_replace($mot, '', $value)) < 8) {
                return true;
            }
        }

        return isset(self::liste()[$value]);
    }

    /** @return array<int, string> */
    private function motsPersonnels(): array
    {
        $mots = [];
        foreach ($this->personnel as $valeur) {
            $valeur = is_string($valeur) ? mb_strtolower(trim($valeur)) : '';
            $mots = [...$mots, $valeur, strstr($valeur, '@', true) ?: '', ...(preg_split('/[\s@.]+/', $valeur) ?: [])];
        }

        return array_values(array_unique(array_filter($mots, fn ($mot) => mb_strlen($mot) >= 4)));
    }

    /** @return array<string, int> */
    private static function liste(): array
    {
        static $liste;

        return $liste ??= array_flip(file(resource_path('security/mots-de-passe-divulgues.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }
}
