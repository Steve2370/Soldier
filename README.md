<p align="center">
  <img src="https://img.shields.io/badge/Laravel-13.x-FF2D20?logo=laravel&logoColor=white" alt="Laravel 13.x">
  <img src="https://img.shields.io/badge/PHP-8.5-777BB4?logo=php&logoColor=white" alt="PHP 8.5">
  <img src="https://img.shields.io/badge/Encrypted--Storage-AES--256--GCM-0A2540" alt="Encrypted storage">
  <img src="https://img.shields.io/badge/License-MIT-green" alt="License MIT">
</p>

<h1 align="center"> Soldier</h1>

<p align="center">
  <strong>Un gestionnaire de mots de passe auto-hébergé, chiffré et open source.</strong><br>
  <a href="https://soldierkey.com">soldierkey.com</a>
</p>

---

## À propos

**Soldier** est un gestionnaire de mots de passe auto-hébergé. Les données sensibles sont chiffrées avec AES-256-GCM et les clés sont protégées par Argon2id. Dans l'implémentation web actuelle, le serveur réalise le déverrouillage pour servir les vues : cette version ne doit donc pas être présentée comme « zero-knowledge » tant que le déchiffrement n'est pas entièrement déplacé côté client.

Le projet est développé avec Laravel en suivant les principes SOLID, et distribué gratuitement avec un soutien volontaire (don) plutôt qu'un modèle payant, pour rester accessible au plus grand nombre.

## - Fonctionnalités

- **Chiffrement des données au repos**
    - Dérivation de clé via **Argon2id**
    - Chiffrement des coffres via **AES-256-GCM**
    - Partage sécurisé de coffres via **RSA-4096**
- **Partage de coffres** avec gestion des permissions (lecture seule, édition)
- **Authentification forte**
    - Passkeys via **WebAuthn**
    - MFA par **TOTP**
    - OAuth (Google, GitHub)
- **Extension Chrome** (Manifest V3) avec Argon2id en WebAssembly pour un remplissage automatique sécurisé
- **Auto-hébergeable** : vous gardez le contrôle total de vos données

## - Architecture

Le projet suit une architecture en couches strictes, pensée pour la testabilité et l'inversion de dépendance :

```
Controller → Request / Policy → Service → Model / Base de données
```

- **Request / Policy** : valide les entrées et centralise les autorisations.
- **Service** : gère la logique métier — orchestration du chiffrement et des flux applicatifs.
- **Interface** : définit le contrat ; les Services dépendent de l'interface via injection de dépendance, jamais de l'implémentation concrète, ce qui garantit le respect du principe d'inversion de dépendance (DIP).
- Un **ServiceProvider** central gère le binding des interfaces vers leurs implémentations.

## - Chaîne cryptographique

```
Mot de passe maître
        │
        ▼
   Argon2id  ──────────►  Clé de chiffrement locale (KEK)
        │
        ▼
  AES-256-GCM  ─────────►  Chiffrement du coffre
        │
        ▼
   RSA-4096  ────────────►  Partage sécurisé entre utilisateurs
```

Le serveur stocke les blobs chiffrés, les enveloppes de clés et une session de déverrouillage chiffrée. La migration vers une architecture zero-knowledge complète reste un chantier distinct : les clés de déverrouillage ne doivent alors plus être traitées par le backend.

## - Stack technique

| Domaine | Technologies |
|---|---|
| **Backend** | Laravel 13.x, PHP 8.5, SQLite, Sanctum |
| **Frontend** | Alpine.js, TypeScript, Vite, Tailwind CSS, Blade |
| **Cryptographie** | AES-256-GCM, Argon2id (`sodium_crypto_pwhash`), RSA-4096, WebCrypto API, argon2-bundled.js (WASM) |
| **Authentification** | WebAuthn, TOTP (`pragmarx/google2fa`), OAuth (Google, GitHub) |
| **Infrastructure** | DigitalOcean, Cloudflare DNS, Nginx, PHP-FPM, Let's Encrypt |
| **Email** | Resend |
| **Extension navigateur** | Chrome (Manifest V3) |

## - Installation

```bash
git clone https://github.com/Steve2370/soldier.git
cd soldier

composer install
npm install

cp .env.example .env
php artisan key:generate

php artisan migrate

npm run build
php artisan serve
```

### Déploiement en production

```bash
# En local, après chaque modification :
git push origin main

# Sur le serveur :
git pull
bash /var/www/deploy.sh
```

>  Les fichiers vidéo (démonstrations, assets marketing) sont stockés hors du dépôt Git dans `/var/www/videos/`, avec un lien symbolique vers `public/videos/`, afin d'éviter les problèmes de Git LFS.

### Tableau de bord d'administration

`/admin` demande un compte administrateur, un courriel vérifié, un second facteur et le master password. Deux commandes facultatives le complètent :

```bash
php artisan soldier:mettre-a-jour-pays    # pays des visiteurs (refait seul chaque mois)
php artisan soldier:importer-paiements    # paiements Stripe déjà reçus, lecture seule chez Stripe
```

Le webhook Stripe doit envoyer `invoice.payment_succeeded`, `invoice.payment_failed` et `charge.refunded` à `/stripe/webhook`.

### Sessions et connexion Google/GitHub

En production HTTPS, vérifier ces valeurs dans le `.env` du serveur :

```ini
SESSION_SAME_SITE=lax
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
```

`SameSite=Strict` empêche le navigateur d’envoyer la session au retour du fournisseur OAuth. La vérification du paramètre `state` échoue alors et Soldier revient au formulaire email/mot de passe. `Lax` autorise ce retour par navigation GET, sans désactiver les vérifications OAuth, les protections CSRF ou les attributs Secure/HttpOnly.

**Une mise à jour Git ne modifie pas le `.env` existant.** Remplacer une ancienne valeur `SESSION_SAME_SITE=strict` par `lax` (ou ajouter la ligne si absente), puis recharger la configuration :

```bash
php artisan config:cache
```

Recommencer ensuite la connexion depuis le bouton Google, sans réutiliser une ancienne URL de retour. Pour une nouvelle identité Google, seul le choix et la confirmation du master password sont demandés. Pour un compte déjà lié à Google, seul le master password existant est demandé, puis la MFA si elle est activée. L’association automatique d’un compte email/mot de passe préexistant reste volontairement refusée.

## - Extension Chrome

L'extension permet le remplissage automatique des identifiants directement dans le navigateur. L'implémentation zero-knowledge complète devra être validée après déplacement de tout le déchiffrement côté client.

Disponible sur le Chrome Web Store.

## -️ Roadmap

- [ ] Sécurité côté serveur : liste à vérifier dans [docs/SECURITE.md](docs/SECURITE.md) ; le code est couvert par la grille OWASP ASVS (`php scripts/score-securite.php`)
- [ ] Procédure de mot de passe du compte oublié, second facteur activé par défaut
- [ ] Application mobile ou remplissage automatique au niveau OS
- [ ] Validation finale de l'extension Chrome sur le Web Store

## - Soutenir le projet

Soldier est **gratuit et open source**. Si l'outil vous est utile, vous pouvez soutenir son développement via le bouton de don PayPal disponible sur [soldierkey.com](https://soldierkey.com) et sur le tableau de bord de l'application.

## - Contribuer

Les contributions sont les bienvenues ! N'hésitez pas à ouvrir une issue ou une pull request.

## - Licence

Ce projet est distribué sous licence [MIT](https://opensource.org/licenses/MIT).

---

<p align="center"><em>Votre mot de passe maître vous appartient. À vous seul.</em></p>
