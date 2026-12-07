<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Étape 1 de la refonte zero-knowledge (docs/ZERO_KNOWLEDGE.md).
 * Ajouts uniquement, tous nullables ou avec défaut : l'application actuelle
 * fonctionne à l'identique et la migration est rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Éléments v2 : identifiant stable (AAD) et clé propre enveloppée par la clé du coffre.
        if (! Schema::hasColumn('elements_coffres', 'uuid')) {
            Schema::table('elements_coffres', fn (Blueprint $t) => $t->uuid('uuid')->nullable()->unique());
        }
        if (! Schema::hasColumn('elements_coffres', 'item_key_encrypted')) {
            Schema::table('elements_coffres', fn (Blueprint $t) => $t->text('item_key_encrypted')->nullable());
        }

        // Preuve de connaissance du master password, sans le master password (bcrypt d'un HKDF de la clé maîtresse).
        if (! Schema::hasColumn('cles_user', 'master_auth_hash')) {
            Schema::table('cles_user', fn (Blueprint $t) => $t->string('master_auth_hash')->nullable());
        }

        // Coffre Famille dont un membre est parti : sa clé doit être renouvelée par le propriétaire.
        if (! Schema::hasColumn('coffres', 'rotation_requise')) {
            Schema::table('coffres', fn (Blueprint $t) => $t->boolean('rotation_requise')->default(false));
        }

        // Secret TOTP chiffré avec APP_KEY : le serveur doit le vérifier avant tout déverrouillage.
        if (! Schema::hasColumn('mfa', 'totp_secret_serveur')) {
            Schema::table('mfa', fn (Blueprint $t) => $t->text('totp_secret_serveur')->nullable());
        }

        // Invitation par élément : clé de chaque élément chiffrée pour le destinataire.
        if (! Schema::hasColumn('invitations_partage', 'item_keys')) {
            Schema::table('invitations_partage', fn (Blueprint $t) => $t->json('item_keys')->nullable());
        }

        if (! Schema::hasTable('partages_elements')) {
            Schema::create('partages_elements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('element_id')->constrained('elements_coffres')->cascadeOnDelete();
                $table->foreignId('proprietaire_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('destinataire_id')->constrained('users')->cascadeOnDelete();
                $table->text('item_key_encrypted');
                $table->enum('permission', ['lecture', 'ecriture'])->default('lecture');
                $table->timestamp('expire_le')->nullable();
                $table->foreignId('invitation_id')->nullable()->constrained('invitations_partage')->nullOnDelete();
                $table->timestamps();
                $table->unique(['element_id', 'destinataire_id']);
                $table->index(['destinataire_id', 'expire_le']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partages_elements');
        foreach ([
            'invitations_partage' => ['item_keys'],
            'mfa' => ['totp_secret_serveur'],
            'coffres' => ['rotation_requise'],
            'cles_user' => ['master_auth_hash'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
        if (Schema::hasColumn('elements_coffres', 'uuid')) {
            Schema::table('elements_coffres', function (Blueprint $t): void {
                $t->dropUnique(['uuid']);
                $t->dropColumn('uuid');
            });
        }
        if (Schema::hasColumn('elements_coffres', 'item_key_encrypted')) {
            Schema::table('elements_coffres', fn (Blueprint $t) => $t->dropColumn('item_key_encrypted'));
        }
    }
};
