<?php

use App\Models\ActivityLog;
use App\Models\ElementCoffre;
use App\Models\SiteVisit;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [
    User::class,
    ElementCoffre::class,
    ActivityLog::class,
    SiteVisit::class,
]])->daily();

// Liens de mot de passe oublié expirés.
Schedule::command('auth:clear-resets')->daily();

// DB-IP publie sa base au début du mois.
Schedule::command('soldier:mettre-a-jour-pays')->monthlyOn(3, '04:20');

// Avant le déploiement de l'étape 3 (zero-knowledge) : ce qui sera migré ou à surveiller.
Artisan::command('soldier:zk-etat', function () {
    $count = fn (string $table, callable $where) => $where(DB::table($table))->count();
    $rows = [
        ['Comptes avec clés', $count('cles_user', fn ($q) => $q), 'info'],
        ['…sans jeton d’autorisation (enregistré au premier déverrouillage web)', $count('cles_user', fn ($q) => $q->whereNull('master_auth_hash')->orWhere('master_auth_hash', '')), 'info'],
        ['TOTP actifs encore chiffrés par la KEK (code de récupération nécessaire)', $count('mfa', fn ($q) => $q->where('type', 'totp')->where('actif', true)->whereNotNull('totp_secret_chiffre')->whereNull('totp_secret_serveur')), 'warning'],
        ['Éléments v1 (nom et URL en clair, migrés au premier déverrouillage)', $count('elements_coffres', fn ($q) => $q->where('version_schema', '<', 2)), 'info'],
        ['Éléments v2', $count('elements_coffres', fn ($q) => $q->where('version_schema', 2)), 'info'],
        ['Partages de coffre (convertis à l’étape 4)', $count('shares_coffre', fn ($q) => $q), 'info'],
        ['Jetons de l’extension (révoqués par la migration de l’étape 3)', $count('personal_access_tokens', fn ($q) => $q->where('name', 'extension-chrome')), 'info'],
    ];
    $this->table(['Mesure', 'Nombre'], array_map(fn ($r) => [$r[0], $r[1]], $rows));
    if ($rows[2][1] > 0) {
        $this->warn('Prévenez ces utilisateurs : ils devront utiliser un code de récupération puis réactiver le TOTP.');
    }
})->purpose('État des données avant la bascule zero-knowledge (lecture seule)');

// Comptes supprimés avant que la suppression ne résilie l'abonnement : à résilier à la main dans Stripe.
Artisan::command('soldier:abonnements-orphelins', function () {
    $rows = DB::table('subscriptions')
        ->join('users', 'users.id', '=', 'subscriptions.user_id')
        ->whereNotNull('users.deleted_at')
        ->whereNotIn('subscriptions.stripe_status', ['canceled', 'incomplete_expired'])
        ->get(['users.id', 'users.deleted_at', 'users.stripe_id as client', 'subscriptions.stripe_id as abonnement', 'subscriptions.stripe_status']);
    if ($rows->isEmpty()) {
        $this->info('Aucun compte supprimé n’a d’abonnement encore actif.');

        return;
    }
    $this->table(['Compte', 'Supprimé le', 'Client Stripe', 'Abonnement', 'État'], $rows->map(fn ($r) => array_values((array) $r))->all());
    $this->warn('Ces abonnements peuvent encore être facturés : résiliez-les dans le tableau de bord Stripe.');
    $this->line('Les comptes déjà purgés (plus de 30 jours) ne sont plus dans la base : vérifiez aussi la liste des abonnements actifs dans Stripe.');
})->purpose('Abonnements Stripe encore actifs de comptes supprimés (lecture seule)');
