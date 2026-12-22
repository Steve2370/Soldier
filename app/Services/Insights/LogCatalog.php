<?php

namespace App\Services\Insights;

/** Sens de chaque action de activity_logs : libellé, catégorie, et ce qui compte comme une connexion. */
final class LogCatalog
{
    public const array CATEGORIES = [
        'connexion' => 'Connexions',
        'securite' => 'Sécurité du compte',
        'coffre' => 'Coffre',
        'partage' => 'Partages',
        'famille' => 'Famille',
        'compte' => 'Comptes',
        'admin' => 'Administration',
        'alerte' => 'Accès refusés',
    ];

    /** action => [libellé, catégorie, ton : bon, mauvais ou neutre] */
    private const array ACTIONS = [
        'connexion' => ['Connexion par mot de passe', 'connexion', 'bon'],
        'connexion_mfa' => ['Connexion avec code MFA', 'connexion', 'bon'],
        'connexion_oauth' => ['Connexion Google ou GitHub', 'connexion', 'bon'],
        'connexion_passkey' => ['Connexion par passkey', 'connexion', 'bon'],
        'extension_deverrouillage' => ['Connexion de l’extension', 'connexion', 'bon'],
        'connexion_echec' => ['Mot de passe refusé', 'connexion', 'mauvais'],
        'mfa_echec' => ['Code MFA refusé', 'connexion', 'mauvais'],
        'coffre_deverrouillage_echec' => ['Master password refusé', 'connexion', 'mauvais'],
        'zk_confirmation_echec' => ['Code du coffre refusé', 'connexion', 'mauvais'],
        'deconnexion' => ['Déconnexion', 'connexion', 'neutre'],
        'mfa_email_desactive' => ['MFA par courriel désactivé', 'securite', 'mauvais'],
        'mfa_totp_active' => ['Authenticator activé', 'securite', 'bon'],
        'mfa_totp_desactive' => ['Authenticator désactivé', 'securite', 'mauvais'],
        'passkey_ajoutee' => ['Passkey ajoutée', 'securite', 'bon'],
        'passkey_supprimee' => ['Passkey supprimée', 'securite', 'neutre'],
        'master_password_change' => ['Master password changé', 'securite', 'neutre'],
        'mot_de_passe_change' => ['Mot de passe changé', 'securite', 'neutre'],
        'mot_de_passe_oublie' => ['Mot de passe oublié demandé', 'securite', 'neutre'],
        'mot_de_passe_reinitialise' => ['Mot de passe réinitialisé par courriel', 'securite', 'neutre'],
        'session_revoquee' => ['Session fermée', 'securite', 'neutre'],
        'sessions_revoquees' => ['Autres sessions fermées', 'securite', 'neutre'],
        'coffre_deverrouille' => ['Coffre déverrouillé', 'coffre', 'neutre'],
        'coffre_migre_v2' => ['Éléments rechiffrés', 'coffre', 'bon'],
        'zk_jeton_enregistre' => ['Premier déverrouillage zero-knowledge', 'coffre', 'bon'],
        'service_cree' => ['Élément ajouté', 'coffre', 'bon'],
        'service_modifie' => ['Élément modifié', 'coffre', 'neutre'],
        'service_supprime' => ['Élément mis à la corbeille', 'coffre', 'neutre'],
        'partage_envoye' => ['Partage envoyé', 'partage', 'neutre'],
        'partage_accepte' => ['Partage accepté', 'partage', 'bon'],
        'partage_revoque' => ['Partage révoqué', 'partage', 'neutre'],
        'invitation_annulee' => ['Invitation annulée', 'partage', 'neutre'],
        'famille_groupe_cree' => ['Groupe Famille créé', 'famille', 'bon'],
        'famille_membre_invite' => ['Membre invité', 'famille', 'neutre'],
        'famille_rejointe' => ['A rejoint une famille', 'famille', 'bon'],
        'famille_refusee' => ['Invitation Famille refusée', 'famille', 'neutre'],
        'famille_membre_retire' => ['Membre retiré', 'famille', 'neutre'],
        'famille_quitte' => ['A quitté la famille', 'famille', 'neutre'],
        'famille_abonnement_expire' => ['Abonnement Famille expiré', 'famille', 'mauvais'],
        'inscription' => ['Inscription', 'compte', 'bon'],
        'compte_supprime' => ['Compte supprimé par son titulaire', 'compte', 'mauvais'],
        'user_supprime' => ['Compte supprimé par l’administration', 'admin', 'mauvais'],
        'famille_offerte' => ['Forfait Famille offert', 'admin', 'neutre'],
        'famille_offre_retiree' => ['Forfait offert retiré', 'admin', 'neutre'],
        'admin_mail_masse' => ['Courriel envoyé', 'admin', 'neutre'],
        'admin_sessions_fermees' => ['Sessions d’un compte fermées', 'admin', 'neutre'],
        'admin_fiche_consultee' => ['Fiche d’un compte consultée', 'admin', 'neutre'],
        'admin_export_excel' => ['Export Excel', 'admin', 'neutre'],
        'admin_export_journal' => ['Export du journal', 'admin', 'neutre'],
        'acces_refuse' => ['Accès refusé (403)', 'alerte', 'mauvais'],
        'limite_atteinte' => ['Limite d’essais atteinte (429)', 'alerte', 'mauvais'],
    ];

    public const array LOGIN_OK = ['connexion', 'connexion_mfa', 'connexion_oauth', 'connexion_passkey', 'extension_deverrouillage'];

    public const array LOGIN_FAILED = ['connexion_echec', 'mfa_echec', 'coffre_deverrouillage_echec', 'zk_confirmation_echec'];

    public static function label(string $action): string
    {
        return self::ACTIONS[$action][0] ?? $action;
    }

    public static function tone(string $action): string
    {
        return self::ACTIONS[$action][2] ?? 'neutre';
    }

    /** @return list<string> */
    public static function actionsOf(string $category): array
    {
        return array_keys(array_filter(self::ACTIONS, fn (array $a) => $a[1] === $category));
    }

    /**
     * Condition SQL : le titulaire a vraiment fait quelque chose. Un mot de passe refusé ou
     * déclaré oublié peut venir d'un attaquant, et une action d'administration n'est pas un usage du produit.
     */
    public static function activitySql(string $alias): string
    {
        $excluded = [...self::LOGIN_FAILED, ...self::actionsOf('admin'), ...self::actionsOf('alerte'), 'mot_de_passe_oublie', 'famille_abonnement_expire', 'compte_supprime'];

        return "{$alias}.user_id IS NOT NULL AND {$alias}.action NOT IN ".Sql::in($excluded);
    }
}
