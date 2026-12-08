<?php

use App\Models\ElementCoffre;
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
]])->daily();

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
