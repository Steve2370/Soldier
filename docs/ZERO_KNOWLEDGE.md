# Soldier — architecture zero-knowledge

Branche `zero-knowledge`, décembre 2026. Ce document décrit l'architecture cible, les formats de données et l'ordre de livraison. Il fait foi pour toutes les étapes de la refonte.

## Objectif

Le serveur ne reçoit jamais le master password, ne détient jamais une clé capable de déchiffrer un coffre et ne voit jamais le contenu, le nom ni l'URL d'un élément. Une copie complète de la base, des sessions et des journaux ne permet de lire aucun coffre sans le master password de son propriétaire.

Ce qui reste visible pour le serveur, par choix : l'adresse courriel et le nom du compte, le nombre d'éléments par coffre, leur type (`login`, `carte`, `note`, `identite`, `cles`, `autre`), l'indicateur favori, les dates de création et de modification, et qui partage avec qui.

## Deux secrets, deux rôles

| Secret | Qui le voit | Sert à |
| --- | --- | --- |
| Mot de passe du compte (ou Google/GitHub, ou passkey) | Serveur (haché en bcrypt) | Ouvrir une session et télécharger les données chiffrées |
| Master password | Navigateur ou extension uniquement | Dériver la clé maîtresse et déverrouiller le coffre |

Le MFA (courriel, TOTP, codes de récupération) protège l'ouverture de session. Le secret TOTP est donc chiffré avec la clé d'application Laravel (`APP_KEY`) et non plus avec la KEK : le serveur doit pouvoir vérifier le code avant tout déverrouillage.

## Hiérarchie de clés

```
master password
  └─ Argon2id (sel 16 o, 64 Mio, 4 passes, parallélisme 1) ──► clé maîtresse MK (32 o)
        ├─ AES-256-GCM ──► vérificateur « soldier-password-manager-verificateur-v1 »   (cles_user.verification_master_key)
        ├─ HKDF-SHA256(info « soldier/v2/auth ») ──► jeton d'autorisation               (haché en bcrypt : cles_user.master_auth_hash)
        └─ AES-256-GCM ──► KEK (32 o, aléatoire)                                       (cles_user.encrypted_kek)
              ├─ AES-256-GCM ──► clé privée RSA-4096 (PKCS#8 PEM)                       (cles_user.encrypted_private_key)
              └─ AES-256-GCM ──► clé de coffre DK (32 o, aléatoire)                      (coffres.data_key_encrypted)
                    └─ AES-256-GCM + AAD ──► clé d'élément IK (32 o, aléatoire)          (elements_coffres.item_key_encrypted)
                          └─ AES-256-GCM + AAD ──► contenu complet de l'élément         (elements_coffres.payload_encrypted)

clé publique RSA-4096 (SPKI PEM, en clair)                                               (cles_user.public_key)
  ├─ RSA-OAEP-SHA256 ──► IK pour un destinataire de partage individuel                   (partages_elements.item_key_encrypted)
  └─ RSA-OAEP-SHA256 ──► DK du coffre Famille pour chaque membre                         (shares_coffre.data_key_destinataire_encrypted)
```

Les formats de `cles_user` et de `coffres.data_key_encrypted` ne changent pas : ce sont ceux que l'extension Chrome lit déjà. Seuls les éléments passent en version 2.

## Formats

### Enveloppe v1 (existante, lecture et clés de compte)

Objet JSON `{"ciphertext": b64, "iv": b64(12 o), "tag": b64(16 o)}`, AES-256-GCM sans données associées. Utilisée pour `encrypted_kek`, `encrypted_private_key`, `verification_master_key` et `coffres.data_key_encrypted`.

Élément v1 : `payload_encrypted`, `iv` et `auth_tag` en colonnes séparées, chiffrés directement avec la DK ; `label` et `url` en clair. Lu uniquement pour la migration.

### Enveloppe v2 (éléments)

Chaîne `2.<iv b64>.<ciphertext‖tag b64>`, AES-256-GCM, IV aléatoire de 12 octets, tag de 16 octets, données associées (AAD) obligatoires :

| Donnée | Clé | AAD |
| --- | --- | --- |
| Clé d'élément IK | DK | `soldier/v2/item-key/<uuid>` |
| Contenu de l'élément | IK | `soldier/v2/item/<uuid>` |

L'`uuid` (v4) est généré par le client à la création et ne change jamais. L'AAD empêche de remplacer le contenu d'un élément par celui d'un autre.

Contenu déchiffré d'un élément v2 :

```json
{ "v": 2, "label": "…", "url": "https://…" , "donnees": { "identifiant": "…", "mot_de_passe": "…", "notes": "…" } }
```

Colonnes d'un élément v2 : `version_schema = 2`, `uuid`, `item_key_encrypted`, `payload_encrypted` (enveloppe v2), `label = ''`, `url = null`, `favicon_url = null`, `iv = ''`, `auth_tag = ''`.

## Connexion : rien de chiffré sans preuve du master password

Avec deux secrets séparés, le mot de passe du compte ne doit pas suffire à télécharger les coffres chiffrés : sinon, quiconque le vole pourrait tenter de deviner le master password hors ligne. Le serveur impose donc trois paliers :

| Palier | Obtenu par | Donne accès à |
| --- | --- | --- |
| `auth:mfa` (10 min) | mot de passe du compte correct, MFA actif | la vérification du code seulement |
| `vault:unlock` (10 min) | mot de passe + MFA, ou OAuth (code d'échange), ou passkey | le sel et les paramètres Argon2id, rien de chiffré |
| `read:services` | preuve du master password : `auth_token` = HKDF(MK) comparé à `master_auth_hash` | clés du compte chiffrées et coffres chiffrés |

Le TOTP est préféré au courriel quand les deux sont actifs (site et API). Les essais de preuve sont limités à 5 par minute et 30 par heure et par compte, site et extension confondus. Un compte sans `master_auth_hash` reçoit dans l'API une réponse 409 qui l'invite à se déverrouiller une fois sur le site (voir « Comptes antérieurs à la bascule »).

API v2 (`routes/api.php`) :

| Méthode | Route | Palier requis | Réponse |
| --- | --- | --- | --- |
| POST | `/api/v2/auth/login` | — | `deverrouillage` ou 428 `mfa_required` |
| POST | `/api/v2/auth/mfa` | `auth:mfa` | `deverrouillage` |
| POST | `/api/v2/auth/extension/echanger-code` | — (code OAuth à usage unique) | `deverrouillage` |
| POST | `/api/v2/vault/unlock` | `vault:unlock` | `pret` : jeton `read:services` et `cles` |
| GET | `/api/v2/vault` | `read:services` | `coffres`, `elements` (v1 et v2), `partages_elements` |

L'API v1 (extension 1.x), qui recevait le master password et renvoyait le coffre déchiffré, est fermée depuis l'étape 3 : ses routes répondent 410 `extension_obsolete`, sauf `POST /api/auth/logout` que l'extension 2.x utilise. La migration `2026_12_08_000001_close_server_side_decryption` révoque les jetons `extension-chrome` émis avant la bascule.

## Site web (étape 3)

Connexion : `/connexion` (courriel) → `/connexion/password` (mot de passe du **compte**) → `/verification-mfa` si le MFA est actif → `/deverrouiller`. OAuth et passkey suivent le même chemin : ils remplacent le mot de passe du compte, jamais le second facteur. Tant que le code MFA n'est pas validé, la session n'est **pas** authentifiée.

| Méthode | Route | Rôle |
| --- | --- | --- |
| POST | `/coffre/kdf` | sel et paramètres Argon2id (rien de chiffré) |
| POST | `/coffre/ancien/code`, `/coffre/ancien/confirmer` | comptes sans `master_auth_hash` : code à 6 chiffres envoyé par courriel, exigé avant le premier jeton |
| POST | `/coffre/deverrouiller` | `auth_token` → matériel chiffré du compte ; la session note seulement *que* la preuve a été faite (`zk.preuve`) |
| POST | `/coffre/initialiser` | nouveau compte OAuth : clés générées par le navigateur |
| POST | `/coffre/verrouiller` | oublie la preuve |
| GET | `/coffre/donnees` | coffres, éléments (corbeille incluse) et partages reçus, tous chiffrés |
| GET | `/coffre/cles` | matériel du compte et clés des coffres possédés (changement de master password) |
| POST, PUT | `/coffre/elements`, `/coffre/elements/{id}` | enveloppes v2 produites par le navigateur |
| POST | `/coffre/migration` | passage v1 → v2 par lots, coffres possédés seulement |
| POST | `/partage/destinataires`, `/partage` | clés publiques, puis invitations avec une IK chiffrée par élément et par destinataire |
| POST | `/famille/creer`, `/famille/destinataire`, `/famille/inviter` | DK Famille créée puis chiffrée pour chaque membre par le navigateur |
| POST, DELETE | `/famille/invitations/{id}/accepter`, `/famille/invitations/{id}` | accord ou refus de la personne invitée ; le coffre Famille ne lui est visible qu'après son accord |
| POST | `/settings/totp/configurer`, `/passkeys/options-inscription` | exigent `auth_token` : le master password est redemandé |

Les pages (`/dashboard`, `/services/{id}`, `/corbeille`, `/partage`, `/famille`…) ne contiennent que leur structure ; le navigateur les remplit après déchiffrement. Les routes du coffre exigent la preuve (`EnsureVaultProof`) : sans elle, une page renvoie vers `/deverrouiller` et une requête JSON reçoit 423. L'inscription envoie, au lieu du master password, les clés chiffrées générées par le navigateur ; un champ `master_password` est refusé partout.

### Comptes antérieurs à la bascule

- **Jeton d'autorisation** : un compte sans `master_auth_hash` n'a rien à quoi comparer le premier jeton reçu : quelqu'un qui connaîtrait seulement le mot de passe du compte pourrait enregistrer le sien, lire les données chiffrées et bloquer le propriétaire. Le serveur exige donc d'abord un code envoyé par courriel (10 minutes, 5 essais), une seule fois par compte ; sans lui, `/coffre/kdf` répond `confirmation_requise` et `/coffre/deverrouiller` répond 409. Le compte reçoit ensuite, avec le sel, son matériel chiffré. Le navigateur vérifie le master password localement (vérificateur), puis envoie son premier jeton, que le serveur enregistre une seule fois.
- **Éléments v1** : au premier déverrouillage, le navigateur rechiffre chaque élément des coffres possédés avec une clé propre (`/coffre/migration`). Le nom et l'URL quittent alors le clair.
- **Partages de coffre existants** : toujours lus (la DK reste chiffrée pour le destinataire) ; leur conversion en partages par élément arrive à l'étape 4.

## Déverrouillage et verrouillage automatique

1. La session s'ouvre par mot de passe du compte, OAuth ou passkey, puis MFA. Aucune clé n'est jamais placée en session.
2. Le client reçoit le sel et les paramètres, dérive MK, envoie la preuve, puis reçoit les clés chiffrées du compte. Il vérifie le vérificateur et déchiffre la KEK et la clé privée.
3. KEK et clé privée sont importées comme `CryptoKey` **non exportables** et rangées dans IndexedDB avec une échéance de 15 minutes, prolongée à chaque activité. Elles survivent à un changement de page, jamais à l'échéance, au bouton « Verrouiller » ou à la déconnexion.
4. Chaque page déchiffre ses données à la volée. Rien de déchiffré n'est stocké.

## Partage

- **Partage individuel** : par élément. Le client du propriétaire chiffre l'IK de chaque élément choisi avec la clé publique du destinataire. Le destinataire ne reçoit jamais la DK.
- **Révocation** : à l'étape 3, le serveur retire immédiatement l'accès (plus aucune donnée servie). À l'étape 4, le client du propriétaire génère en plus une nouvelle IK, rechiffre l'élément et rechiffre l'IK pour les destinataires restants, au cas où l'ancien destinataire aurait conservé la clé.
- **Famille** : partage du coffre Famille entier (DK chiffrée pour chaque membre). Au retrait d'un membre, le client du propriétaire génère une nouvelle DK et de nouvelles IK pour tout le coffre. Si le retrait vient du serveur (membre qui quitte, fin d'abonnement), le coffre est marqué `rotation_requise` et la rotation se fait au prochain déverrouillage du propriétaire. À l'étape 3, le marquage est fait et signalé au propriétaire ; la rotation elle-même arrive à l'étape 4.

## Opérations sensibles

Changement de master password, désactivation du MFA et suppression du compte exigent le jeton d'autorisation dérivé de MK, vérifié par le serveur contre `master_auth_hash` (limité comme le déverrouillage). La suppression fonctionne ainsi aussi pour les comptes Google et GitHub ; elle résilie d'abord l'abonnement chez Stripe et s'arrête si Stripe ne confirme pas. Le serveur sait ainsi que l'utilisateur connaît le master password sans jamais le recevoir.

Au changement de master password, le client génère aussi une nouvelle KEK et rechiffre la clé privée et les DK de **tous** ses coffres (le serveur refuse s'il en manque un) : une ancienne sauvegarde ouverte avec l'ancien master password ne donne plus accès aux données actuelles. Les jetons de l'extension sont révoqués.

## Ordre de livraison

| Étape | Contenu | Déployable seule |
| --- | --- | --- |
| 1. Fondations | Conception, bibliothèque crypto client testée, colonnes v2, secret TOTP sous `APP_KEY` | Oui, invisible pour les utilisateurs |
| 2. API v2 et extension 2.0 | Connexion par paliers avec preuve du master password ; l'extension lit les éléments v1 et v2 et les partages par élément | Oui : déployer le serveur, puis publier l'extension, avant l'étape 3 |
| 3. Bascule | Connexion sans master password, déverrouillage local, lecture et écriture chiffrées dans le navigateur, migration v1 → v2 au premier déverrouillage | Oui, après publication de l'extension 2.0 |
| 4. Partage | Partage par élément, Famille avec rotation, migration des anciens partages | Oui |
| 5. Nettoyage | Suppression du code crypto serveur, page d'accueil, documentation, nouvel audit | Oui |

## Limites assumées

- Un serveur compromis pourrait servir un JavaScript modifié qui vole le master password à la saisie. C'est la limite de tout gestionnaire web (Bitwarden, 1Password web) ; l'extension, dont le code est figé par le Chrome Web Store, n'y est pas exposée. Atténuations : CSP stricte, intégrité des scripts, audit externe.
- Les comptes TOTP dont le secret n'a pas été converti aux étapes 1–2 (aucune connexion TOTP réussie depuis) ne peuvent plus valider ce code, ni sur le site ni dans l'API, car le serveur n'a plus la KEK : ils utilisent un code de récupération puis réactivent le TOTP. `php artisan soldier:zk-etat` les compte avant le déploiement.
- Les favicons révèlent les domaines au serveur au moment de l'affichage (proxy `/favicon` ; l'image reste 14 jours en cache sous une empreinte HMAC, sans le nom du site). Choix de Beltran (8 déc. 2026) : activés par défaut, comme Bitwarden ; un réglage propre au navigateur (Paramètres → Sécurité) les coupe, et l'on revient alors aux initiales et icônes de type.
- La clé publique d'un destinataire est fournie par le serveur. Le formulaire de partage affiche son empreinte pour une vérification hors ligne ; un serveur malveillant pourrait sinon substituer sa propre clé.
- Une injection de script sur le site exposerait les clés déverrouillées. La CSP n'autorise que nos fichiers JavaScript, sans script en ligne ni `eval`, et interdit d'envoyer des données à un autre site (voir [SECURITE.md](SECURITE.md)).
- La recherche dans un partage par adresse courriel indique si un compte existe, car il faut sa clé publique pour chiffrer.
