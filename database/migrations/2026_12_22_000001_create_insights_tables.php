<?php

use App\Services\Insights\LogCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tableau de bord d'administration.
 *
 * - site_visits : pages vues, ANONYMES : ni IP, ni cookie, ni compte. Le visiteur est une
 *   empreinte qui change chaque jour, avec un sel remplacé (donc perdu) le lendemain.
 * - user_presence : dernier passage de chaque compte. À part, pour ne pas réécrire la ligne
 *   users à chaque page.
 * - stripe_payments : paiements annoncés par Stripe (webhook) ou importés. Ni carte, ni adresse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $table): void {
            $table->id();
            $table->char('visitor', 16);
            $table->char('session', 16)->index();
            $table->string('path');
            $table->string('referrer', 120)->nullable();
            $table->string('source', 40)->default('direct');
            $table->char('country', 2)->nullable();
            $table->string('device', 12);
            $table->string('browser', 20);
            $table->string('os', 20);
            $table->boolean('is_member')->default(false);
            $table->timestamp('created_at')->index();
            $table->index(['visitor', 'created_at']);
        });

        Schema::create('user_presence', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->index();
        });

        Schema::create('stripe_payments', function (Blueprint $table): void {
            $table->id();
            $table->string('stripe_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12); // paid, failed ou refunded
            $table->unsignedInteger('amount'); // cents
            $table->char('currency', 3);
            $table->timestamp('occurred_at')->index();
            $table->index(['status', 'occurred_at']);
        });

        if (! Schema::hasIndex('activity_logs', ['user_id', 'created_at'])) {
            Schema::table('activity_logs', fn (Blueprint $table) => $table->index(['user_id', 'created_at']));
        }

        // Point de départ : le dernier geste connu de chacun, d'après le journal (90 jours).
        DB::insert('INSERT INTO user_presence (user_id, last_seen_at)
            SELECT l.user_id, MAX(l.created_at) FROM activity_logs l JOIN users u ON u.id = l.user_id
            WHERE l.created_at IS NOT NULL AND '.LogCatalog::activitySql('l').' GROUP BY l.user_id');
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_payments');
        Schema::dropIfExists('user_presence');
        Schema::dropIfExists('site_visits');
        if (Schema::hasIndex('activity_logs', ['user_id', 'created_at'])) {
            Schema::table('activity_logs', fn (Blueprint $table) => $table->dropIndex(['user_id', 'created_at']));
        }
    }
};
