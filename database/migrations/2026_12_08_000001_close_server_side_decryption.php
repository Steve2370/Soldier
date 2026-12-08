<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Étape 3 de la refonte zero-knowledge : le serveur ne déchiffre plus rien.
 * Les jetons de l'extension émis avant la bascule (API v1, qui recevait le coffre
 * déchiffré) sont révoqués ; l'extension 2.x se reconnecte une fois.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', 'App\\Models\\User')
                ->where('name', 'extension-chrome')
                ->delete();
        }
    }

    public function down(): void
    {
        // Rien à restaurer : un jeton révoqué ne peut pas être recréé.
    }
};
