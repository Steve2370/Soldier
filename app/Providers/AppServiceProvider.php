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
use App\Services\Insights\GeoIp;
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
        $this->app->singleton(GeoIp::class);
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
            // Étape 2 (/connexion/password) : le compte visé est celui de la session, le
            // seul que le contrôleur utilise. Un « email » envoyé dans le corps ne doit
            // jamais choisir le compteur, sinon il suffit de le changer à chaque essai.
            $etapeMotDePasse = $request->routeIs('connexion.password.post');
            $compte = self::normaliserEmail($etapeMotDePasse ? session('login_email') : $request->input('email'));
            $limites = [
                Limit::perMinute(5)->by('compte-ip:'.$compte.'|'.$request->ip()),
                Limit::perMinute(30)->by('ip:'.$request->ip()),
            ];

            return $etapeMotDePasse ? [...$limites, ...self::limitesHorairesParCompte($compte, $request)] : $limites;
        });

        RateLimiter::for('inscription', function (Request $request) {
            return Limit::perHour(5)->by($request->ip());
        });

        // Mot de passe oublié : la même limite que l'adresse ait un compte ou non. Le nombre de
        // courriels par compte, toutes adresses IP confondues, est borné dans AccountPasswordReset.
        RateLimiter::for('mot-de-passe-oublie', function (Request $request) {
            $email = self::normaliserEmail($request->input('email'));

            return [
                Limit::perHour(5)->by('oublie:'.$email.'|'.$request->ip()),
                Limit::perHour(20)->by('oublie-ip:'.$request->ip()),
            ];
        });

        // API v2 : le mot de passe du compte, par adresse et par IP.
        RateLimiter::for('vault-login', function (Request $request) {
            $email = self::normaliserEmail($request->input('email'));

            return [
                Limit::perMinute(5)->by('vault-login:'.$email.'|'.$request->ip()),
                Limit::perMinute(30)->by('vault-login-ip:'.$request->ip()),
                ...self::limitesHorairesParCompte($email, $request),
            ];
        });

        // Preuve du master password : chaque essai raté est une tentative en ligne sur le master password.
        RateLimiter::for('vault-unlock', function (Request $request) {
            $cle = 'vault-unlock:'.($request->user()?->id ?? $request->ip());

            return [Limit::perMinute(5)->by($cle), Limit::perHour(30)->by($cle.'|h')];
        });

        // Mot de passe actuel demandé pour en changer : une session ouverte ne doit pas permettre de le deviner.
        RateLimiter::for('mot-de-passe-compte', function (Request $request) {
            $cle = 'mot-de-passe-compte:'.($request->user()?->id ?? $request->ip());

            return [Limit::perMinute(5)->by($cle), Limit::perHour(20)->by($cle.'|h')];
        });

        // Comptes antérieurs à la bascule : envoi du code de confirmation par courriel.
        RateLimiter::for('ancien-coffre-code', function (Request $request) {
            $cle = 'ancien-coffre-code:'.($request->user()?->id ?? $request->ip());

            return [Limit::perMinute(2)->by($cle), Limit::perHour(6)->by($cle.'|h')];
        });

        RateLimiter::for('mfa', function (Request $request) {
            $cle = ($request->user()?->id ?? 'invite').'|'.$request->ip();

            return Limit::perMinute(5)->by($cle);
        });
    }

    /**
     * Essais lents ou répartis sur plusieurs adresses IP. Le plafond par compte est dix fois
     * celui d'une adresse IP : une seule machine ne peut pas bloquer la connexion de quelqu'un.
     *
     * @return array<int, Limit>
     */
    private static function limitesHorairesParCompte(string $compte, Request $request): array
    {
        return [
            Limit::perHour(20)->by('compte-ip-heure:'.$compte.'|'.$request->ip()),
            Limit::perHour(200)->by('compte-heure:'.$compte),
        ];
    }

    private static function normaliserEmail(mixed $email): string
    {
        return is_string($email) ? mb_strtolower(trim($email)) : '';
    }
}
