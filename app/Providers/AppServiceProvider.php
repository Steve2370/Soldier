<?php

namespace App\Providers;

use App\Listeners\StripeEventListener;
use App\Models\ElementCoffre;
use App\Policies\ElementCoffrePolicy;
use App\Services\Auth\Contracts\UserRegistrationNotificationInterface;
use App\Services\Auth\Contracts\VerificationEmailInterface;
use App\Services\Auth\UserRegistrationNotificationService;
use App\Services\Auth\VerificationEmailService;
use App\Services\Billing\CashierFamilyBillingGateway;
use App\Services\Billing\Contracts\FamilyBillingGateway;
use App\Services\Coffre\Contracts\ElementPayloadInterface;
use App\Services\Coffre\ElementPayload;
use App\Services\Notifications\Contracts\MailDeliveryInterface;
use App\Services\Notifications\MailDelivery;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Cashier\Events\WebhookReceived;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(FamilyBillingGateway::class,
            CashierFamilyBillingGateway::class);
        $this->app->bind(VerificationEmailInterface::class,
            VerificationEmailService::class);
        $this->app->bind(MailDeliveryInterface::class,
            MailDelivery::class);
        $this->app->bind(ElementPayloadInterface::class,
            fn ($app) => new ElementPayload($app['config']->get('vault.payloads')));
        $this->app->bind(
            UserRegistrationNotificationInterface::class,
            UserRegistrationNotificationService::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(WebhookReceived::class, StripeEventListener::class);
        Gate::policy(ElementCoffre::class, ElementCoffrePolicy::class);

        $this->registerRateLimiters();
    }

    /**
     * Limiteurs de débit pour les points d'entrée sensibles à l'énumération/brute-force :
     * mot de passe de connexion, inscription (anti-création de comptes en masse) et code
     * MFA (email/TOTP — sans cela, un code à 6 chiffres est devinable en un temps
     * raisonnable une fois une session pré-authentifiée obtenue).
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('connexion', function (Request $request) {
            // L'email est dans le corps de la requête à l'étape 1 (/connexion) et
            // uniquement en session à l'étape 2 (/connexion/password).
            $email = $request->input('email') ?? session('login_email');
            $cle = strtolower((string) $email).'|'.$request->ip();

            return Limit::perMinute(5)->by($cle);
        });

        RateLimiter::for('inscription', function (Request $request) {
            return Limit::perHour(5)->by($request->ip());
        });

        // API v2 : le mot de passe du compte, par adresse et par IP.
        RateLimiter::for('vault-login', function (Request $request) {
            $email = is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : '';

            return [Limit::perMinute(5)->by('vault-login:'.$email.'|'.$request->ip()), Limit::perMinute(30)->by('vault-login-ip:'.$request->ip())];
        });

        // Preuve du master password : chaque essai raté est une tentative en ligne sur le master password.
        RateLimiter::for('vault-unlock', function (Request $request) {
            $cle = 'vault-unlock:'.($request->user()?->id ?? $request->ip());

            return [Limit::perMinute(5)->by($cle), Limit::perHour(30)->by($cle.'|h')];
        });

        RateLimiter::for('mfa', function (Request $request) {
            $cle = ($request->user()?->id ?? 'invite').'|'.$request->ip();

            return Limit::perMinute(5)->by($cle);
        });
    }
}
