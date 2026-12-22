<?php

namespace App\Helpers;

/**
 * État d'authentification gardé en session entre le premier facteur et le MFA.
 *
 * Depuis la bascule zero-knowledge, aucune clé n'est jamais placée en session :
 * le coffre se déverrouille dans le navigateur (voir App\Services\Vault\VaultSession).
 */
class SessionHelper
{
    private const string MFA_VERIFIE = 'auth.mfa_verifie';

    private const string MFA_USER_ID = 'auth.mfa_user_id_pending';

    private const string MFA_TYPE = 'auth.mfa_type';

    private const string MFA_EXPIRES = 'auth.mfa_expires_at';

    private const string MFA_REMEMBER = 'auth.mfa_remember';

    private const string MFA_VIA = 'auth.mfa_via';

    /** Mot de passe au moment du premier facteur : le changer annule un code encore attendu ailleurs. */
    public const string MFA_EMPREINTE = 'auth.mfa_empreinte';

    /** Premier facteur réussi : l'utilisateur n'est PAS connecté tant que le code n'est pas validé. */
    public static function stockerMfaPendante(int $userId, string $type, bool $remember = false, string $via = 'password'): void
    {
        session()->forget(self::MFA_VERIFIE);
        session([
            self::MFA_USER_ID => $userId,
            self::MFA_TYPE => $type,
            self::MFA_EXPIRES => now()->addMinutes(10)->timestamp,
            self::MFA_REMEMBER => $remember,
            self::MFA_VIA => $via,
        ]);
    }

    /** Identifiant de l'utilisateur en attente de MFA, si le défi n'a pas expiré. */
    public static function obtenirMfaUserIdPending(): ?int
    {
        $id = session(self::MFA_USER_ID);
        if (! is_int($id) || (int) session(self::MFA_EXPIRES, 0) <= now()->timestamp) {
            return null;
        }

        return $id;
    }

    public static function typeMfaPending(): ?string
    {
        $type = session(self::MFA_TYPE);

        return is_string($type) ? $type : null;
    }

    public static function mfaRemember(): bool
    {
        return session(self::MFA_REMEMBER) === true;
    }

    public static function mfaVia(): string
    {
        $via = session(self::MFA_VIA);

        return is_string($via) ? $via : 'password';
    }

    public static function effacerMfaPendante(): void
    {
        session()->forget([self::MFA_USER_ID, self::MFA_TYPE, self::MFA_EXPIRES, self::MFA_REMEMBER, self::MFA_VIA, self::MFA_EMPREINTE]);
    }

    public static function marquerMfaVerifie(): void
    {
        session([self::MFA_VERIFIE => true]);
    }

    public static function mfaVerifie(): bool
    {
        return session(self::MFA_VERIFIE, false) === true;
    }

    /** Efface tout état d'authentification intermédiaire (déconnexion, nouvelle tentative). */
    public static function effacer(): void
    {
        self::effacerMfaPendante();
        session()->forget(['totp_secret_pending', 'codes_recuperation_afficher', self::MFA_VERIFIE, 'zk.preuve', 'zk.ancien_code', 'zk.ancien_confirme']);
    }
}
