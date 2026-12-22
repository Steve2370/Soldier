<?php

use App\Http\Controllers\Admin\DirectoryController;
use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\InsightsController;
use App\Http\Controllers\Admin\JournalController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminFamilyGrantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FamilleController;
use App\Http\Controllers\FaviconController;
use App\Http\Controllers\GenerateurController;
use App\Http\Controllers\PartageController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TrashController;
use App\Http\Controllers\Vault\ElementController;
use App\Http\Controllers\Vault\UnlockController;
use App\Http\Controllers\Vault\VaultDataController;
use App\Http\Controllers\WelcomeController;
use App\Http\Middleware\EnsureStripeWebhookConfigured;
use App\Services\Auth\Contracts\VerificationEmailInterface;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\WebhookController;

Route::get('/pricing', [PricingController::class, 'index'])->name('pricing');

Route::middleware('guest')->group(function () {
    Route::get('/welcome', [WelcomeController::class, 'index'])->name('welcome');
    Route::get('/connexion', [AuthController::class, 'showConnexion'])->name('connexion');
    Route::post('/connexion', [AuthController::class, 'verifierEmail'])->middleware('throttle:connexion')->name('connexion.post');
    Route::get('/connexion/password', [AuthController::class, 'showPassword'])->name('connexion.password');
    Route::post('/connexion/password', [AuthController::class, 'connecter'])->middleware('throttle:connexion')->name('connexion.password.post');
    Route::get('/inscription', [AuthController::class, 'showInscription'])->name('inscription');
    Route::post('/inscription', [AuthController::class, 'inscrire'])->middleware('throttle:inscription')->name('inscription.post');
});

// Mot de passe du compte oublié. Le lien porte l'identifiant du compte, jamais son adresse : nginx note les liens ouverts.
Route::prefix('mot-de-passe')->name('mot-de-passe.')->group(function () {
    Route::get('/oublie', [PasswordResetController::class, 'show'])->name('oublie');
    Route::post('/oublie', [PasswordResetController::class, 'send'])->middleware('throttle:mot-de-passe-oublie')->name('oublie.post');
    Route::get('/lien/{user}/{token}', [PasswordResetController::class, 'open'])->whereNumber('user')->middleware('throttle:20,1,mot-de-passe-lien')->name('lien');
    Route::get('/nouveau', [PasswordResetController::class, 'edit'])->name('nouveau');
    Route::post('/nouveau', [PasswordResetController::class, 'update'])->middleware('throttle:10,1,mot-de-passe-nouveau')->name('nouveau.post');
});

Route::get('/verification-mfa', [AuthController::class, 'showMfa'])->name('mfa.verify');
Route::post('/verification-mfa', [AuthController::class, 'verifierMfa'])->middleware('throttle:mfa')->name('mfa.verify.post');
Route::post('/verification-mfa/renvoyer', [AuthController::class, 'renvoyerMfa'])->middleware('throttle:2,1')->name('mfa.resend');

Route::get('/auth/github/redirect', [AuthController::class, 'redirectGithub'])->name('auth.github.redirect');
Route::get('/auth/github/callback', [AuthController::class, 'callbackGithub'])->name('auth.github.callback');
Route::get('/auth/google/redirect', [AuthController::class, 'redirectGoogle'])->name('auth.google.redirect');
Route::get('/auth/google/callback', [AuthController::class, 'callbackGoogle'])->name('auth.google.callback');

Route::get('/', fn () => auth()->check()
    ? redirect()->route('dashboard')
    : app(WelcomeController::class)->index());

Route::middleware(['auth'])->group(function () {
    Route::get('/oauth/master-password', [AuthController::class, 'ancienneConfigurationOauth'])->name('oauth.master-password');
    Route::post('/deconnexion', [AuthController::class, 'deconnexion'])->name('deconnexion');

    // Déverrouillage dans le navigateur : le master password ne quitte jamais l'appareil.
    Route::get('/deverrouiller', [UnlockController::class, 'show'])->name('coffre.deverrouiller');
    Route::post('/coffre/kdf', [UnlockController::class, 'kdf'])->middleware('throttle:30,1,coffre-kdf')->name('coffre.kdf');
    Route::post('/coffre/deverrouiller', [UnlockController::class, 'unlock'])->middleware('throttle:vault-unlock')->name('coffre.deverrouiller.post');
    // Comptes antérieurs à la bascule : code par courriel avant d'enregistrer le premier jeton.
    Route::post('/coffre/ancien/code', [UnlockController::class, 'sendLegacyCode'])->middleware('throttle:ancien-coffre-code')->name('coffre.ancien.code');
    Route::post('/coffre/ancien/confirmer', [UnlockController::class, 'confirmLegacyCode'])->middleware('throttle:10,1,coffre-ancien-confirmer')->name('coffre.ancien.confirmer');
    Route::post('/coffre/initialiser', [UnlockController::class, 'initialize'])->middleware('throttle:inscription')->name('coffre.initialiser');
    Route::post('/coffre/verrouiller', [UnlockController::class, 'lock'])->name('coffre.verrouiller');

    Route::get('/email/verify', function () {
        return view('auth.verify-email');
    })->name('verification.notice');

    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();

        return redirect()->route('dashboard')->with('toast', [
            'type' => 'success',
            'titre' => 'Email vérifié !',
            'message' => 'Votre compte est maintenant actif.',
        ]);
    })->middleware('signed')->name('verification.verify');

    Route::post('/email/verification-notification', function (Request $request, VerificationEmailInterface $delivery) {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }
        $sent = $delivery->send($request->user());

        return back()->with('toast', [
            'type' => $sent ? 'success' : 'warning',
            'titre' => $sent ? 'Email envoyé' : 'Envoi indisponible',
            'message' => $sent ? 'Un nouveau lien de vérification a été envoyé.' : 'Votre compte est conservé. Réessayez l’envoi du lien plus tard.',
        ]);
    })->middleware('throttle:6,1')->name('verification.send');
});

Route::middleware(['auth', 'verified', 'vault.unlocked'])->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/corbeille', [TrashController::class, 'index'])->name('corbeille');
    Route::patch('/corbeille/{id}/restaurer', [TrashController::class, 'restore'])->whereNumber('id')->name('corbeille.restaurer');
    Route::get('/services/creer', [DashboardController::class, 'creer'])->name('services.creer');
    Route::get('/services/{element}', [DashboardController::class, 'afficher'])->name('services.afficher');
    Route::get('/services/{element}/modifier', [DashboardController::class, 'modifier'])->name('services.modifier');
    Route::delete('/services/{element}', [ElementController::class, 'destroy'])->name('services.supprimer');
    Route::patch('/services/{element}/favori', [ElementController::class, 'favorite'])->name('services.favori');

    // Données chiffrées : le navigateur déchiffre et chiffre, le serveur range.
    Route::get('/coffre/donnees', [VaultDataController::class, 'index'])->name('coffre.donnees');
    Route::get('/coffre/cles', [VaultDataController::class, 'keys'])->name('coffre.cles');
    // Préfixe propre à chaque limite : sans lui, Laravel compte toutes les routes « throttle:N,M »
    // d'un utilisateur ensemble (créer dix éléments bloquerait ensuite le partage).
    Route::post('/coffre/elements', [ElementController::class, 'store'])->middleware('throttle:120,1,coffre-ecriture')->name('coffre.elements.store');
    Route::put('/coffre/elements/{element}', [ElementController::class, 'update'])->middleware('throttle:120,1,coffre-ecriture')->name('coffre.elements.update');
    Route::post('/coffre/migration', [ElementController::class, 'migrate'])->middleware('throttle:30,1,coffre-migration')->name('coffre.migration');

    Route::get('/favicon', [FaviconController::class, 'afficher'])->middleware('throttle:300,1,favicon')->name('favicon');

    Route::get('/generateur', [GenerateurController::class, 'index'])->name('generateur');

    Route::get('/partage', [PartageController::class, 'index'])->name('partage.index');
    Route::post('/partage/destinataires', [PartageController::class, 'destinataires'])->middleware('throttle:20,1,partage-destinataires')->name('partage.destinataires');
    Route::post('/partage', [PartageController::class, 'envoyer'])->middleware('throttle:10,1,partage-envoi')->name('partage.envoyer');
    Route::delete('/partage/elements/{partage}', [PartageController::class, 'revoquerElement'])->name('partage.elements.revoquer');
    Route::delete('/partage/{share}', [PartageController::class, 'revoquer'])->name('partage.revoquer');
    Route::patch('/partage/{invitation}/annuler', [PartageController::class, 'annulerInvitation'])->name('partage.annuler');

    Route::post('/passkeys/options-inscription', [PasskeyController::class, 'optionsInscription'])->middleware('throttle:vault-unlock')->name('passkeys.options-inscription');
    Route::post('/passkeys/inscrire', [PasskeyController::class, 'inscrire'])->block(10, 10)->name('passkeys.inscrire');
    Route::delete('/passkeys/{passkey}', [PasskeyController::class, 'supprimer'])->name('passkeys.supprimer');

    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/avatar', [SettingsController::class, 'changerAvatar'])->name('settings.avatar');
    Route::delete('/settings/avatar', [SettingsController::class, 'supprimerAvatar'])->name('settings.avatar.supprimer');
    Route::post('/settings/mfa/email/activer', [SettingsController::class, 'activerMfaEmail'])->middleware('throttle:3,1,mfa-email')->name('settings.mfa.email.activer');
    Route::post('/settings/mfa/email/desactiver', [SettingsController::class, 'desactiverMfaEmail'])->middleware('throttle:vault-unlock')->name('settings.mfa.email.desactiver');
    Route::post('/settings/totp/configurer', [SettingsController::class, 'configurerTotp'])->middleware('throttle:vault-unlock')->name('settings.totp.configurer');
    Route::post('/settings/totp/valider', [SettingsController::class, 'validerTotp'])->middleware('throttle:10,1,totp-valider')->name('settings.totp.valider');
    Route::post('/settings/totp/desactiver', [SettingsController::class, 'desactiverTotp'])->middleware('throttle:vault-unlock')->name('settings.totp.desactiver');
    Route::post('/settings/mot-de-passe', [SettingsController::class, 'changerMotDePasse'])->middleware('throttle:vault-unlock')->name('settings.mot-de-passe');
    Route::post('/settings/nom', [SettingsController::class, 'changerNom'])->name('settings.nom');
    Route::delete('/settings/compte', [SettingsController::class, 'supprimerCompte'])->middleware('throttle:vault-unlock')->name('settings.compte.supprimer');
    Route::post('/settings/mot-de-passe/compte', [SettingsController::class, 'changerMotDePasseCompte'])->middleware('throttle:mot-de-passe-compte')->name('settings.mot-de-passe.compte');
    Route::get('/settings/sessions', [SettingsController::class, 'sessions'])->name('settings.sessions');
    Route::delete('/settings/sessions/{sessionId}', [SettingsController::class, 'revoquerSession'])->name('settings.sessions.revoquer');
    Route::delete('/settings/sessions', [SettingsController::class, 'revoquerToutesSessions'])->name('settings.sessions.revoquer.toutes');

    Route::post('/pricing/checkout', [PricingController::class, 'checkout'])->name('pricing.checkout');
    Route::get('/pricing/succes', [PricingController::class, 'succes'])->name('pricing.succes');
    Route::get('/pricing/portail', [PricingController::class, 'portail'])->name('pricing.portail');
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    // Analyse
    Route::get('/', [InsightsController::class, 'overview'])->name('index');
    Route::get('/en-direct', [InsightsController::class, 'live'])->name('live');
    Route::get('/audience', [InsightsController::class, 'audience'])->name('audience');
    Route::get('/coffres', [InsightsController::class, 'vaults'])->name('vaults');
    Route::get('/finances', [InsightsController::class, 'finances'])->name('finances');
    Route::view('/export', 'admin.export')->name('export');
    Route::get('/export/excel', ExportController::class)->middleware('throttle:10,1,admin-export')->name('export.excel');

    // Sécurité
    Route::get('/connexions', [InsightsController::class, 'logins'])->name('logins');
    Route::get('/logs', [JournalController::class, 'index'])->name('logs');
    Route::get('/logs/export', [JournalController::class, 'export'])->name('logs.export');

    // Gestion
    Route::get('/utilisateurs', [DirectoryController::class, 'users'])->name('users');
    Route::get('/utilisateurs/{user}', [DirectoryController::class, 'user'])->whereNumber('user')->name('users.show');
    Route::get('/familles', [DirectoryController::class, 'families'])->name('families');
    Route::get('/courriels', [DirectoryController::class, 'emails'])->name('emails');
    Route::delete('/users/{user}', [AdminController::class, 'supprimerUser'])->name('users.supprimer');
    Route::delete('/users/{user}/sessions', [AdminController::class, 'deconnecterUser'])->name('users.sessions.fermer');
    Route::put('/users/{user}/family-grant', [AdminFamilyGrantController::class, 'store'])->name('users.family-grant.store');
    Route::delete('/users/{user}/family-grant', [AdminFamilyGrantController::class, 'destroy'])->name('users.family-grant.destroy');
    Route::post('/mail', [AdminController::class, 'envoyerMail'])->middleware('throttle:10,1,admin-mail')->name('mail.envoyer');
});

Route::post('/stripe/webhook', [WebhookController::class, 'handleWebhook'])
    ->middleware(EnsureStripeWebhookConfigured::class)->name('cashier.webhook');

Route::middleware(['auth', 'verified', 'famille', 'vault.unlocked'])->prefix('famille')->name('famille.')->group(function () {
    Route::get('/', [FamilleController::class, 'index'])->name('index');
    Route::post('/creer', [FamilleController::class, 'creerGroupe'])->middleware('famille:titulaire')->name('creer');
    Route::post('/destinataire', [FamilleController::class, 'destinataire'])->middleware(['famille:titulaire', 'throttle:20,1,famille-destinataire'])->name('destinataire');
    Route::post('/inviter', [FamilleController::class, 'inviter'])->middleware(['famille:titulaire', 'throttle:10,1,famille-invitation'])->name('inviter');
    Route::post('/invitations/{member}/accepter', [FamilleController::class, 'accepter'])->name('invitations.accepter');
    Route::delete('/invitations/{member}', [FamilleController::class, 'refuser'])->name('invitations.refuser');
    Route::delete('/membres/{member}', [FamilleController::class, 'retirer'])->name('retirer');
    Route::delete('/quitter', [FamilleController::class, 'quitter'])->name('quitter');
});

Route::get('/privacy', fn () => view('privacy'))->name('privacy');
Route::get('/invitation/{token}', [PartageController::class, 'accepter'])
    ->middleware(['auth', 'verified', 'vault.unlocked'])->name('partage.accepter');

Route::post('/passkeys/options-connexion', [PasskeyController::class, 'optionsConnexion'])->middleware('throttle:30,1,passkey-options')->name('passkeys.options-connexion');
Route::post('/passkeys/connecter', [PasskeyController::class, 'connecter'])->middleware('throttle:connexion')->block(10, 10)->name('passkeys.connecter');
