# Sécurité de Soldier

Ce document décrit les règles que le code applique. Il se met à jour dans la même PR que le code concerné. La conception cryptographique est dans [ZERO_KNOWLEDGE.md](ZERO_KNOWLEDGE.md).

## Score

La grille [`securite/asvs-5.0.csv`](securite/asvs-5.0.csv) reprend les 253 exigences des niveaux 1 et 2 de [OWASP ASVS 5.0](https://github.com/OWASP/ASVS/tree/v5.0.0), sans en écarter aucune.

```bash
php scripts/score-securite.php
```

Score = conformes / (conformes + non conformes). Les exigences sans objet (`NA`) et celles qui dépendent du serveur, donc invérifiables depuis le code (`NV`), sont comptées à part. C'est une auto-évaluation : elle ne remplace pas un test d'intrusion par un tiers.

Les attaques simulées sont dans `tests/Feature/Attaques` et `tests/Browser/e2e.test.mjs`. La colonne `attaques` de la grille les relie aux exigences, et le script peut vérifier qu'elles passent vraiment :

```bash
php vendor/bin/phpunit --group attaque --log-junit storage/logs/attaques.xml
php scripts/score-securite.php storage/logs/attaques.xml
```

## Chemins de connexion

| Chemin | Premier facteur | Second facteur | Coffre |
| --- | --- | --- | --- |
| Courriel et mot de passe | mot de passe du compte | TOTP ou courriel si activé | master password |
| Google, GitHub | compte du fournisseur, adresse vérifiée | TOTP ou courriel si activé | master password |
| Passkey | appareil avec biométrie ou code | compris dans la passkey ; le code est aussi demandé si le MFA est actif | master password |
| Extension (API v2) | mot de passe, ou code d'échange de 60 s | idem | preuve du master password |

- Google et GitHub ne contrôlent que la connexion. La session de Soldier a ensuite sa propre durée ; se déconnecter de Google ne ferme pas Soldier, et inversement.
- Le master password n'est jamais envoyé. Il est redemandé pour ajouter ou retirer un second facteur, ajouter une passkey et supprimer le compte.
- Administration : courriel vérifié, second facteur validé dans la session et master password prouvé depuis moins de 60 minutes.

## Mots de passe

- **Compte** : 12 caractères au minimum, 72 octets au maximum (limite de bcrypt), aucune règle de composition, aucune expiration. Refusés : les 20 000 mots de passe de 12 caractères ou plus les plus fréquents dans des fuites connues (`resources/security`), moins de 5 caractères différents, et ceux formés surtout de « soldier », « soldierkey », du nom ou de l'adresse de la personne.
- **Master password** : 12 caractères au minimum, vérifié dans le navigateur, seul endroit où il existe.
- Les comptes existants gardent leur mot de passe ; la règle s'applique au prochain changement.
- **Mot de passe du compte oublié** (`/mot-de-passe/oublie`) : un lien à usage unique, valable 30 minutes, part à l'adresse du compte. Il ne connecte pas : il change le mot de passe, ferme toutes les sessions et l'extension, puis la connexion se refait avec le second facteur. Une connexion commencée avec l'ancien mot de passe et en attente de son code est annulée. La réponse est la même, dans le même délai, que l'adresse ait un compte ou non.
- Avec le MFA par courriel, une boîte de courriel volée donne donc accès à la session, mais ni au coffre ni à l'administration, qui exigent le master password. Authenticator évite ce risque.
- Un compte dont le coffre n'a pas été ouvert depuis la bascule zero-knowledge n'a pas droit à ce lien : sa boîte de courriel suffirait alors pour télécharger son coffre chiffré. Le courriel l'explique.
- Un master password oublié est irrécupérable, par conception. Changer le mot de passe du compte ne touche pas au coffre.

## Sessions

| Élément | Inactivité | Durée maximale |
| --- | --- | --- |
| Session web | 30 min | fermeture du navigateur, ou « Se souvenir de moi » 30 jours |
| Cookie « appareil connu » (évite l’alerte, ne donne aucun droit) | aucune | 400 jours |
| Clés dans le navigateur | 15 min | 12 h (preuve du coffre côté serveur) |
| Jeton de l'extension | aucune | 30 jours |
| Lien « mot de passe oublié » | aucune | 30 min, une seule fois |
| Jetons d'étape de l'extension | aucune | 10 min |

Le nombre de sessions n'est pas limité : une personne utilise plusieurs appareils. Changer le mot de passe du compte ou le master password, ou choisir « Déconnecter tous les autres appareils », ferme toutes les autres sessions, les jetons de l'extension et les cookies « Se souvenir de moi ». Un administrateur peut faire de même pour un compte. L'écart avec NIST SP 800-63B (30 jours au lieu de 24 h) est accepté parce que le coffre exige toujours le master password.

## Autorisations

| Objet | Propriétaire | Partage en lecture | Partage en écriture | Famille |
| --- | --- | --- | --- | --- |
| Élément : lire | oui | oui | oui | oui, après acceptation |
| Élément : modifier le contenu | oui | non | oui | selon la permission |
| Élément : changer sa clé, supprimer | oui | non | non (oui pour un partage de coffre) | selon la permission |
| Partager, révoquer | oui | non | non | propriétaire du groupe |

- Règles dans `ElementCoffrePolicy`, `ShareCoffre::isValide` et les contrôleurs. Tout le reste est refusé.
- Créer un groupe ou inviter exige son propre forfait Famille. Une invitation ne donne accès à rien avant l'accord de la personne.
- Champs jamais modifiables par une requête : `is_admin`, `email_verified_at`, `family_granted_at`, `stripe_id`, `remember_token`.

## Limites

| Action | Limite |
| --- | --- |
| Mot de passe du compte (site et API) | 5/min et 20/h par compte et IP, 30/min par IP, 200/h par compte |
| Code MFA | 5/min, et 5 essais ratés bloquent 10 min |
| Master password (déverrouiller, MFA, passkey, suppression) | 5/min et 30/h par compte |
| Mot de passe actuel, pour le changer | 5/min et 20/h par compte |
| Mot de passe oublié | 5/h par adresse et IP, 20/h par IP, 5 courriels/h par compte |
| Inscription | 5/h par IP |
| Code MFA par courriel (activation) | 3/min |
| Options de connexion par passkey | 30/min |
| Invitations Famille / recherche d'un destinataire | 10/min / 20/min |
| Icônes de sites | 300/min |
| Exports Excel, courriels de l'administration | 10/min chacun |

- La limite par compte est dix fois celle d'une adresse IP : une seule machine ne peut pas bloquer la connexion de quelqu'un.
- Opérations coûteuses : Argon2id est calculé par le navigateur. Le serveur ne fait que bcrypt, l'appel aux icônes (5 s au plus, résultat gardé 14 jours) et l'envoi des courriels.
- Un groupe Famille compte 6 personnes au plus. Un compte jamais vérifié et vide libère son adresse après 24 h.
- Si le serveur est derrière Cloudflare, nginx doit rétablir l'adresse IP réelle (`real_ip`) et n'accepter ces en-têtes que de Cloudflare. Sinon, les limites par IP visent Cloudflare et non l'attaquant.

## Validation

- Toute entrée est validée sur le serveur (`app/Http/Requests`, `ClientCryptoRules`) : type, longueur, valeurs permises. La validation dans le navigateur n'est qu'un confort.
- Clés et contenus : enveloppes au format exact ; RSA-4096 ; Argon2id à 64 Mio au minimum. Un secret en clair ou un champ `master_password` est refusé.
- Cohérence : un élément reste dans un coffre possédé ; une clé partagée correspond à un destinataire et à un élément autorisés ; le changement de master password remplace les clés de tous les coffres ou d'aucun.

## Fichiers

Un seul envoi existe : la photo de profil. JPEG, PNG, GIF ou WebP, 2 Mo au maximum, type vérifié dans le contenu, nom aléatoire. SVG, HTML et archives sont refusés. Il n'y a pas d'antivirus. nginx ne doit jamais exécuter de PHP dans `storage/`.

## Pages web

La CSP est posée par `SecurityHeaders`. Conséquences pour le code :

- aucun `<script>` dans une page, aucun `onclick` : le code va dans `resources/js` et lit ses données dans `data-props` ;
- Alpine est la version `@alpinejs/csp` : une expression reste simple (pas de fonction fléchée, `?.`, `??`, ni plusieurs instructions) et `&&` évalue toujours ses deux côtés ;
- une balise `<style>` porte `nonce="{{ Vite::cspNonce() }}"` ;
- un nouveau service externe s'ajoute à la CSP et au tableau ci-dessous.

## Services externes

| Service | Usage | Données envoyées |
| --- | --- | --- |
| Stripe | forfait Famille | adresse, identifiant client |
| Google, GitHub | connexion facultative | aucune, lecture de l'identifiant et de l'adresse |
| Resend | courriels | adresse, nom, contenu du courriel |
| Google Favicons | icônes, réglage désactivable | domaine du site, depuis notre serveur |
| DB-IP | base de pays, téléchargée une fois par mois | aucune : la recherche du pays se fait sur notre serveur |

Aucune adresse fournie par une personne n'est appelée par le serveur.

## Cryptographie

| Clé | Algorithme | Où | Renouvellement |
| --- | --- | --- | --- |
| Clé maîtresse | Argon2id | navigateur, jamais stockée | changement de master password |
| KEK | AES-256-GCM | base, chiffrée par la clé maîtresse | changement de master password |
| Clé privée RSA-4096 | RSA-OAEP-SHA256 | base, chiffrée par la KEK | aucun |
| Clé de coffre, clé d'élément | AES-256-GCM | base, chiffrées | prévu à l'étape 4 |
| `APP_KEY` | AES-256-CBC et HMAC-SHA256 | `.env` | en cas de fuite : ancienne clé dans `APP_PREVIOUS_KEYS`, puis `config:cache` |
| Mots de passe, codes | bcrypt, coût 12 | base | au changement du mot de passe |
| Clés Stripe, Google, GitHub, Resend | selon le service | `.env` | en cas de fuite ou de départ d'une personne |

`APP_KEY` protège les secrets TOTP, les sessions et les cookies, jamais le contenu des coffres. TOTP utilise HMAC-SHA1, imposé par la norme.

**Limite connue** : après le départ d'un membre, la clé du coffre Famille n'est pas encore renouvelée. Le serveur coupe l'accès, et le propriétaire est averti.

## Données

| Niveau | Exemples | Règles |
| --- | --- | --- |
| Secret | contenu du coffre, clés, master password | chiffré dans le navigateur, jamais dans un journal ou un cache |
| Sensible | hachages, secrets TOTP, jetons | haché ou chiffré, jamais affiché ni journalisé |
| Personnel | nom, adresse, IP, domaine d'une icône | accès du titulaire et de l'administration ; adresse effacée des journaux à la suppression du compte |
| Public | pages d'accueil et de tarifs | aucune |

Les éléments d'avant décembre 2026 gardent leur nom et leur adresse web en clair jusqu'au premier déverrouillage de leur propriétaire, qui les convertit. Un élément supprimé reste 30 jours dans la corbeille.

L'administration ne montre d'un coffre que des nombres, des types et des dates. Ni ses pages ni ses exports ne contiennent le nom d'un coffre, le nom ou l'adresse web d'un élément, ou une donnée chiffrée. `AdminInsightsTest` le vérifie sur chaque page et sur le fichier Excel.

Une fiche de compte montre les IP et appareils du journal, et les autres comptes vus depuis la même IP. Chaque ouverture d'une fiche et chaque export sont journalisés.

## Journaux

| Journal | Contenu | Accès | Durée |
| --- | --- | --- | --- |
| `activity_logs` | date UTC, compte, action, IP, pays, navigateur | administration | 90 jours |
| `site_visits` | page (modèle de la route), provenance, pays, appareil, empreinte du jour ; ni IP, ni cookie, ni compte | administration | 25 mois |
| `user_presence` | dernier passage de chaque compte | administration | vie du compte |
| `stripe_payments` | référence, montant, état, date ; ni carte, ni adresse | administration | conservé, détaché du compte à sa suppression |
| `storage/logs/laravel.log` | erreurs techniques, type d'exception | accès au serveur | à régler avec `LOG_STACK=daily` et `LOG_DAILY_DAYS` |
| nginx | requêtes | accès au serveur | réglage du serveur |

Sont journalisés : connexions réussies et échouées, MFA, passkeys, changements de mot de passe, partages, administration, refus 403 et limites 429 (10/min par IP au plus). Une description ne contient ni adresse courriel, ni secret, ni adresse web complète. L'effacement exige la tâche planifiée `php artisan schedule:run` chaque minute.

L'empreinte de `site_visits` est un hachage de l'IP, du navigateur et d'un sel remplacé chaque jour au même endroit du cache : une fois le sel remplacé, on ne peut ni revenir à l'IP, ni relier deux jours.

Signes à surveiller (page Connexions de l'administration) : beaucoup de `connexion_echec` ou `limite_atteinte` depuis une même IP, ou une action d'administration que personne n'a faite.

## Dépendances

`composer.lock` et `package-lock.json` font l'inventaire. `composer audit` et `npm audit` se lancent avant chaque déploiement. Délai de correction : critique 48 h, élevée 7 jours, moyenne 30 jours, faible 90 jours. Mises à jour générales chaque mois.

## À vérifier sur le serveur

- `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `BCRYPT_ROUNDS=12`, `.env` lisible seulement par l'application
- TLS 1.2 et 1.3 seulement, redirection de HTTP vers HTTPS, méthode TRACE refusée, `.git` inaccessible, aucune liste de dossiers
- racine web sur `public/`, horloge synchronisée, sauvegarde chiffrée de la base
