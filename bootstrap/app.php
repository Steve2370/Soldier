<?php

use App\Http\Middleware\EnsureVaultProof;
use App\Http\Middleware\HasFamilySubscription;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\RecordSiteVisit;
use App\Http\Middleware\SecurityHeaders;
use App\Services\Logs\RefusedRequestLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [RecordSiteVisit::class]);
        // Choix du thème, écrit par le navigateur (resources/js/admin/theme.ts) : ni secret, ni identifiant.
        $middleware->encryptCookies(except: ['soldier-theme']);
        $middleware->redirectGuestsTo(fn () => route('connexion'));
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'vault.unlocked' => EnsureVaultProof::class,
            'admin' => IsAdmin::class,
            'famille' => HasFamilySubscription::class,
        ]);
        $middleware->trimStrings(except: [
            'password',
            'mot_de_passe',
            'passphrase_ssh',
            'cle_privee',
            'master_password',
            'ancien_master_password',
            'nouveau_master_password',
            'nouveau_master_password_confirmation',
            'ancien_mot_de_passe',
            'nouveau_mot_de_passe',
            'nouveau_mot_de_passe_confirmation',
            'mot_de_passe_actuel',
        ]);

        $middleware->validateCsrfTokens(except: [
            'stripe/webhook',
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'password', 'password_confirmation', 'current_password', 'ancien_mot_de_passe', 'mot_de_passe_actuel',
            'nouveau_mot_de_passe', 'nouveau_mot_de_passe_confirmation',
            'master_password', 'master_password_confirmation', 'ancien_master_password',
            'nouveau_master_password', 'nouveau_master_password_confirmation', 'auth_token',
            'mot_de_passe', 'passphrase_ssh', 'cle_privee', 'totp_secret', 'code',
            'numero', 'cvv', 'code_pin', 'contenu', 'notes', 'champs_personnels',
        ]);
        // L'API (extension) et les appels fetch reçoivent toujours du JSON, jamais
        // les pages d'erreur HTML de resources/views/errors.
        $exceptions->shouldRenderJsonWhen(
            fn ($request) => $request->is('api/*') || $request->expectsJson()
        );
        $exceptions->render(function (HttpException $e, $request) {
            RefusedRequestLog::record($e, $request);
            if ($e->getStatusCode() === 403 && ! $request->expectsJson()
                && ! $request->is('api/*', 'stripe/webhook')) {
                return redirect()->back()->with('toast', [
                    'type' => 'error',
                    'titre' => 'Accès refusé',
                    'message' => $e->getMessage() ?: 'Vous n\'avez pas les permissions nécessaires.',
                ]);
            }
        });
    })->create();
